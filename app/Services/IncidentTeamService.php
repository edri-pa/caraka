<?php

namespace App\Services;

use App\Exceptions\InvalidWorkflowAction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class IncidentTeamService
{
    public const ALLOWED_STATUSES = ['ditugaskan', 'ditangani'];

    public function __construct(
        private IncidentWorkflow $workflow,
        private IncidentBroadcaster $broadcaster,
        private IncidentStatistics $statistics,
    ) {
    }

    public function canAccess(int $incidentId, object $user): bool
    {
        if (! DB::table('incidents')->where('id', $incidentId)->exists()) {
            return false;
        }

        if (in_array($user->role, ['dispatcher', 'admin'], true)) {
            return true;
        }

        if ($user->role !== 'responder' || $user->agency_id === null) {
            return false;
        }

        return DB::table('incident_agencies')
            ->where('incident_id', $incidentId)
            ->where('agency_id', $user->agency_id)
            ->exists();
    }

    public function depart(
        int $incidentId,
        object $actor,
        ?int $agencyId = null,
        ?string $label = null,
        ?string $note = null,
        ?int $minutesAgo = null,
    ): int {
        $teamId = DB::transaction(function () use ($incidentId, $actor, $agencyId, $label, $note, $minutesAgo) {
            $incident = $this->lockIncident($incidentId);

            if (! in_array($incident->status, self::ALLOWED_STATUSES, true)) {
                throw new InvalidWorkflowAction('Keberangkatan hanya bisa dicatat saat laporan berstatus Ditugaskan atau Ditangani.');
            }

            $responder = $actor->role === 'responder';
            $agencyId = $responder ? (int) $actor->agency_id : $agencyId;

            if ($agencyId === null || ! DB::table('incident_agencies')->where('incident_id', $incidentId)->where('agency_id', $agencyId)->exists()) {
                throw new InvalidWorkflowAction('Instansi tersebut tidak ditugaskan pada laporan ini.');
            }

            if ($responder) {
                $aktif = DB::table('incident_teams')
                    ->join('incidents', 'incidents.id', '=', 'incident_teams.incident_id')
                    ->where('incident_teams.leader_user_id', $actor->id)
                    ->whereNull('incident_teams.arrived_at')
                    ->whereNull('incident_teams.stopped_at')
                    ->whereNotIn('incidents.status', IncidentWorkflow::TERMINAL)
                    ->exists();

                if ($aktif) {
                    throw new InvalidWorkflowAction('Anda masih memiliki tim yang sedang menuju lokasi. Tandai tiba atau batalkan dulu.');
                }
            }

            $waktu = $this->resolveTime($actor, $minutesAgo, (string) $incident->reported_at, 'Waktu keberangkatan tidak boleh sebelum laporan masuk.');
            $nama = $this->cleanText($label, 60) ?? $this->defaultLabel($incidentId, $agencyId);

            $dipakai = DB::table('incident_teams')
                ->where('incident_id', $incidentId)
                ->where('agency_id', $agencyId)
                ->whereNull('stopped_at')
                ->whereRaw('lower(label) = ?', [mb_strtolower($nama)])
                ->exists();

            if ($dipakai) {
                throw new InvalidWorkflowAction('Label tim sudah dipakai oleh instansi ini pada laporan ini.');
            }

            $catatan = $this->cleanText($note, 120);
            $sumber = $responder ? 'responder' : 'dispatcher';

            $id = DB::table('incident_teams')->insertGetId([
                'incident_id' => $incidentId,
                'agency_id' => $agencyId,
                'leader_user_id' => $responder ? $actor->id : null,
                'label' => $nama,
                'departed_at' => $waktu->format('Y-m-d H:i:s'),
                'departed_source' => $sumber,
                'departed_note' => $catatan,
                'departed_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $instansi = DB::table('agencies')->where('id', $agencyId)->value('name');

            $this->log($incidentId, $actor, 'tim_berangkat', $incident->status, "Tim {$nama} ({$instansi}) berangkat; ".$this->sumberTeks($sumber, $catatan).'.');

            return $id;
        });

        $this->broadcaster->notify($incidentId, 'status');

        return $teamId;
    }

    public function arrive(int $incidentId, int $teamId, object $actor, ?string $note = null, ?int $minutesAgo = null): void
    {
        DB::transaction(function () use ($incidentId, $teamId, $actor, $note, $minutesAgo) {
            $incident = $this->lockIncident($incidentId);

            if (in_array($incident->status, IncidentWorkflow::TERMINAL, true)) {
                throw new InvalidWorkflowAction('Laporan sudah ditutup; kedatangan tidak bisa dicatat.');
            }

            $team = DB::table('incident_teams')
                ->where('id', $teamId)
                ->where('incident_id', $incidentId)
                ->lockForUpdate()
                ->first();

            if ($team === null) {
                throw new InvalidWorkflowAction('Tim tidak ditemukan pada laporan ini.');
            }

            if ($team->stopped_at !== null) {
                throw new InvalidWorkflowAction('Tim ini sudah dibatalkan.');
            }

            if ($team->arrived_at !== null) {
                throw new InvalidWorkflowAction('Kedatangan tim ini sudah dicatat.');
            }

            $responder = $actor->role === 'responder';

            if ($responder && (int) $team->leader_user_id !== (int) $actor->id) {
                throw new InvalidWorkflowAction('Hanya pimpinan tim yang dapat menandai tiba.');
            }

            $waktu = $this->resolveTime($actor, $minutesAgo, (string) $team->departed_at, 'Waktu tiba tidak boleh sebelum waktu berangkat.');
            $catatan = $this->cleanText($note, 120);
            $sumber = $responder ? 'responder' : 'dispatcher';

            DB::table('incident_teams')->where('id', $teamId)->update([
                'arrived_at' => $waktu->format('Y-m-d H:i:s'),
                'arrived_source' => $sumber,
                'arrived_note' => $catatan,
                'arrived_by' => $actor->id,
                'updated_at' => now(),
            ]);

            $this->log($incidentId, $actor, 'tim_tiba', $incident->status, "Tim {$team->label} tiba di lokasi; ".$this->sumberTeks($sumber, $catatan).'.');

            $utama = DB::table('incident_agencies')
                ->where('incident_id', $incidentId)
                ->where('agency_id', $team->agency_id)
                ->where('role', 'utama')
                ->exists();

            if ($utama && $incident->status === 'ditugaskan') {
                $statusTujuan = 'ditangani';
                $catatanStatus = 'Tim '.$team->label.' tiba di lokasi.';
                $this->workflow->transition($incidentId, $statusTujuan, $actor->id, $catatanStatus);
            }
        });

        $this->broadcaster->notify($incidentId, 'status');
    }

    public function cancel(int $incidentId, int $teamId, object $actor, ?string $reason = null): void
    {
        DB::transaction(function () use ($incidentId, $teamId, $actor, $reason) {
            $incident = $this->lockIncident($incidentId);

            if (in_array($incident->status, IncidentWorkflow::TERMINAL, true)) {
                throw new InvalidWorkflowAction('Laporan sudah ditutup.');
            }

            $team = DB::table('incident_teams')
                ->where('id', $teamId)
                ->where('incident_id', $incidentId)
                ->lockForUpdate()
                ->first();

            if ($team === null) {
                throw new InvalidWorkflowAction('Tim tidak ditemukan pada laporan ini.');
            }

            if ($team->arrived_at !== null || $team->stopped_at !== null) {
                throw new InvalidWorkflowAction('Tim ini sudah tiba atau sudah dibatalkan.');
            }

            if ($actor->role === 'responder' && (int) $team->leader_user_id !== (int) $actor->id) {
                throw new InvalidWorkflowAction('Hanya pimpinan tim yang dapat membatalkan keberangkatan.');
            }

            $alasan = $this->cleanText($reason, 120);

            DB::table('incident_teams')->where('id', $teamId)->update([
                'stopped_at' => now(),
                'stopped_reason' => $alasan,
                'updated_at' => now(),
            ]);

            $this->log($incidentId, $actor, 'tim_batal', $incident->status, "Keberangkatan tim {$team->label} dibatalkan".($alasan ? ": {$alasan}" : '').'.');
        });

        $this->broadcaster->notify($incidentId, 'status');
    }

    /** Data untuk panel "Perjalanan tim" di halaman detail laporan. */
    public function panel(int $incidentId, object $user): array
    {
        $incident = DB::table('incidents')->where('id', $incidentId)->first(['id', 'status']);
        $dispatcher = in_array($user->role, ['dispatcher', 'admin'], true);
        $terbuka = $incident !== null && ! in_array($incident->status, IncidentWorkflow::TERMINAL, true);

        $baris = DB::table('incident_teams')
            ->join('agencies', 'agencies.id', '=', 'incident_teams.agency_id')
            ->leftJoin('users', 'users.id', '=', 'incident_teams.leader_user_id')
            ->where('incident_teams.incident_id', $incidentId)
            ->orderBy('incident_teams.departed_at')
            ->orderBy('incident_teams.id')
            ->get(['incident_teams.*', 'agencies.name as agency_name', 'users.name as leader_name']);

        $tim = [];
        $timSaya = null;

        foreach ($baris as $t) {
            $batal = $t->stopped_at !== null;
            $aktif = $terbuka && ! $batal && $t->arrived_at === null;
            $milikSaya = $t->leader_user_id !== null && (int) $t->leader_user_id === (int) $user->id;
            $durasi = null;

            if (! $batal && $t->arrived_at !== null) {
                $detik = Carbon::parse($t->arrived_at)->getTimestamp() - Carbon::parse($t->departed_at)->getTimestamp();
                $durasi = $this->statistics->formatDuration($detik >= 0 ? $detik : null);
            }

            $row = [
                'id' => (int) $t->id,
                'label' => $t->label,
                'instansi' => $t->agency_name,
                'pimpinan' => $dispatcher ? $t->leader_name : null,
                'berangkat' => $this->waktu($t->departed_at),
                'sumber_berangkat' => $this->sumberTeks($t->departed_source, $t->departed_note),
                'tiba' => $t->arrived_at !== null ? $this->waktu($t->arrived_at) : null,
                'sumber_tiba' => $t->arrived_source !== null ? $this->sumberTeks($t->arrived_source, $t->arrived_note) : null,
                'durasi' => $durasi,
                'batal' => $batal,
                'alasan' => $t->stopped_reason,
                'aktif' => $aktif,
                'milik_saya' => $milikSaya,
            ];

            $tim[] = $row;

            if ($aktif && $milikSaya) {
                $timSaya = $row;
            }
        }

        $instansi = $dispatcher
            ? DB::table('incident_agencies')
                ->join('agencies', 'agencies.id', '=', 'incident_agencies.agency_id')
                ->where('incident_agencies.incident_id', $incidentId)
                ->orderBy('agencies.name')
                ->pluck('agencies.name', 'agencies.id')
                ->all()
            : [];

        return [
            'tim' => $tim,
            'dispatcher' => $dispatcher,
            'terbuka' => $terbuka,
            'bisa_berangkat' => $terbuka && in_array($incident->status, self::ALLOWED_STATUSES, true),
            'tim_saya' => $timSaya,
            'instansi' => $instansi,
        ];
    }

    private function lockIncident(int $incidentId): object
    {
        $incident = DB::table('incidents')
            ->where('id', $incidentId)
            ->lockForUpdate()
            ->first(['id', 'status', 'reported_at']);

        if ($incident === null) {
            throw new InvalidWorkflowAction('Laporan tidak ditemukan.');
        }

        return $incident;
    }

    /** Responder selalu memakai waktu server. Dispatcher boleh mencatat mundur (maksimal 180 menit), tidak sebelum $paling_awal. */
    private function resolveTime(object $actor, ?int $minutesAgo, string $palingAwal, string $pesan): Carbon
    {
        $sekarang = now();

        if ($actor->role === 'responder' || $minutesAgo === null || $minutesAgo <= 0) {
            return $sekarang;
        }

        $waktu = (clone $sekarang)->subMinutes(min($minutesAgo, 180));

        if ($waktu->lt(Carbon::parse($palingAwal))) {
            throw new InvalidWorkflowAction($pesan);
        }

        return $waktu;
    }

    private function defaultLabel(int $incidentId, int $agencyId): string
    {
        $n = DB::table('incident_teams')->where('incident_id', $incidentId)->where('agency_id', $agencyId)->count() + 1;

        while (DB::table('incident_teams')
            ->where('incident_id', $incidentId)
            ->where('agency_id', $agencyId)
            ->whereNull('stopped_at')
            ->whereRaw('lower(label) = ?', [mb_strtolower('Tim '.$n)])
            ->exists()) {
            $n++;
        }

        return 'Tim '.$n;
    }

    private function cleanText(?string $nilai, int $maks): ?string
    {
        $nilai = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $nilai) ?? '');
        $nilai = mb_substr($nilai, 0, $maks);

        return $nilai === '' ? null : $nilai;
    }

    private function sumberTeks(string $sumber, ?string $catatan): string
    {
        return $sumber === 'dispatcher'
            ? 'dicatat dispatcher'.($catatan ? ': '.$catatan : '')
            : 'dicatat responder';
    }

    private function waktu(string $timestamp): string
    {
        return Carbon::parse($timestamp, config('app.timezone'))->setTimezone('Asia/Jakarta')->format('d-m H:i');
    }

    private function log(int $incidentId, object $actor, string $action, string $status, string $note): void
    {
        DB::table('incident_logs')->insert([
            'incident_id' => $incidentId,
            'user_id' => $actor->id,
            'action' => $action,
            'from_status' => $status,
            'to_status' => $status,
            'note' => $note,
            'created_at' => now(),
        ]);
    }
}
