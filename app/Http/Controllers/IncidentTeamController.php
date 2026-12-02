<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidWorkflowAction;
use App\Services\IncidentTeamService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class IncidentTeamController
{
    public function __construct(private IncidentTeamService $teams)
    {
    }

    public function depart(Request $request, int $id): RedirectResponse
    {
        $user = $this->pengguna($request, $id);

        $data = $request->validate([
            'agency_id' => ['nullable', 'integer'],
            'label' => ['nullable', 'string', 'max:60'],
            'catatan' => ['nullable', 'string', 'max:120'],
            'menit_lalu' => ['nullable', 'integer', 'min:0', 'max:180'],
        ]);

        return $this->jalankan($id, 'Keberangkatan tim dicatat.', fn () => $this->teams->depart(
            $id,
            $user,
            isset($data['agency_id']) ? (int) $data['agency_id'] : null,
            $data['label'] ?? null,
            $data['catatan'] ?? null,
            isset($data['menit_lalu']) ? (int) $data['menit_lalu'] : null,
        ));
    }

    public function arrive(Request $request, int $id, int $team): RedirectResponse
    {
        $user = $this->pengguna($request, $id);

        $data = $request->validate([
            'catatan' => ['nullable', 'string', 'max:120'],
            'menit_lalu' => ['nullable', 'integer', 'min:0', 'max:180'],
        ]);

        return $this->jalankan($id, 'Kedatangan tim dicatat.', fn () => $this->teams->arrive(
            $id,
            $team,
            $user,
            $data['catatan'] ?? null,
            isset($data['menit_lalu']) ? (int) $data['menit_lalu'] : null,
        ));
    }

    public function cancel(Request $request, int $id, int $team): RedirectResponse
    {
        $user = $this->pengguna($request, $id);

        $data = $request->validate([
            'alasan' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->jalankan($id, 'Keberangkatan tim dibatalkan.', fn () => $this->teams->cancel(
            $id,
            $team,
            $user,
            $data['alasan'] ?? null,
        ));
    }

    private function pengguna(Request $request, int $id): object
    {
        $user = $request->user();

        abort_unless($this->teams->canAccess($id, $user), 404);

        return $user;
    }

    private function jalankan(int $id, string $sukses, Closure $aksi): RedirectResponse
    {
        try {
            $aksi();
        } catch (InvalidWorkflowAction $e) {
            return redirect()->route('staf.laporan.show', $id)->withErrors(['aksi' => $e->getMessage()]);
        }

        return redirect()->route('staf.laporan.show', $id)->with('sukses', $sukses);
    }
}
