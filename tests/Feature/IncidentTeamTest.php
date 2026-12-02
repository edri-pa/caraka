<?php

namespace Tests\Feature;

use App\Events\IncidentUpdated;
use App\Models\User;
use App\Services\IncidentStatistics;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IncidentTeamTest extends TestCase
{
    use RefreshDatabase;

    private int $kategoriId;

    private int $medis;

    private int $damkar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kategoriId = DB::table('categories')->insertGetId([
            'name' => 'Uji', 'slug' => 'uji', 'base_priority' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->medis = $this->buatInstansi('medis');
        $this->damkar = $this->buatInstansi('damkar');
    }

    private function buatInstansi(string $jenis): int
    {
        return DB::table('agencies')->insertGetId([
            'name' => 'Instansi '.$jenis, 'type' => $jenis, 'is_demo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function buatLaporan(string $status = 'ditugaskan', ?string $dilaporkan = null): int
    {
        return DB::table('incidents')->insertGetId([
            'category_id' => $this->kategoriId,
            'reference' => strtoupper(substr(md5(uniqid('', true)), 0, 10)),
            'location' => null,
            'location_source' => 'manual',
            'status' => $status,
            'assigned_agency_id' => $this->medis,
            'reported_at' => $dilaporkan ?? now()->subHour()->format('Y-m-d H:i:s'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function tugaskan(int $laporan, int $instansi, string $peran = 'utama'): void
    {
        DB::table('incident_agencies')->insert([
            'incident_id' => $laporan, 'agency_id' => $instansi, 'role' => $peran, 'assigned_at' => now(),
        ]);
    }

    private function responder(int $instansi, string $nama = 'Responder Uji'): User
    {
        return User::factory()->create(['role' => 'responder', 'agency_id' => $instansi, 'name' => $nama]);
    }

    private function dispatcher(): User
    {
        return User::factory()->create(['role' => 'dispatcher']);
    }

    private function buatTim(int $laporan, string $berangkat, ?string $tiba = null, ?string $batal = null): int
    {
        return DB::table('incident_teams')->insertGetId([
            'incident_id' => $laporan,
            'agency_id' => $this->medis,
            'label' => 'Tim '.uniqid(),
            'departed_at' => $berangkat,
            'departed_source' => 'dispatcher',
            'arrived_at' => $tiba,
            'arrived_source' => $tiba ? 'dispatcher' : null,
            'stopped_at' => $batal,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_responder_berangkat_membuat_tim_dan_tercatat(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $user = $this->responder($this->medis);

        $this->actingAs($user)
            ->post("/staf/laporan/{$id}/tim/berangkat", ['label' => ''])
            ->assertRedirect(route('staf.laporan.show', $id))
            ->assertSessionHasNoErrors();

        $tim = DB::table('incident_teams')->where('incident_id', $id)->first();

        $this->assertSame('Tim 1', $tim->label);
        $this->assertSame($user->id, (int) $tim->leader_user_id);
        $this->assertSame($this->medis, (int) $tim->agency_id);
        $this->assertSame('responder', $tim->departed_source);
        $this->assertNull($tim->arrived_at);

        $log = DB::table('incident_logs')->where('incident_id', $id)->where('action', 'tim_berangkat')->first();

        $this->assertNotNull($log);
        $this->assertStringContainsString('Tim 1', $log->note);
        $this->assertSame($user->id, (int) $log->user_id);
    }

    public function test_responder_yang_tidak_ditugaskan_mendapat_404(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);

        $this->actingAs($this->responder($this->damkar))
            ->post("/staf/laporan/{$id}/tim/berangkat")
            ->assertNotFound();

        $this->assertDatabaseCount('incident_teams', 0);
    }

    public function test_berangkat_ditolak_bila_status_laporan_tidak_sesuai(): void
    {
        $user = $this->responder($this->medis);

        foreach (['diverifikasi', 'selesai'] as $status) {
            $id = $this->buatLaporan($status);
            $this->tugaskan($id, $this->medis);

            $this->actingAs($user)
                ->post("/staf/laporan/{$id}/tim/berangkat")
                ->assertSessionHasErrors('aksi');
        }

        $this->assertDatabaseCount('incident_teams', 0);
    }

    public function test_satu_pimpinan_hanya_boleh_punya_satu_tim_aktif(): void
    {
        $a = $this->buatLaporan();
        $this->tugaskan($a, $this->medis);
        $b = $this->buatLaporan();
        $this->tugaskan($b, $this->medis);
        $user = $this->responder($this->medis);

        $this->actingAs($user)->post("/staf/laporan/{$a}/tim/berangkat")->assertSessionHasNoErrors();
        $this->actingAs($user)->post("/staf/laporan/{$b}/tim/berangkat")->assertSessionHasErrors('aksi');

        $this->assertSame(0, DB::table('incident_teams')->where('incident_id', $b)->count());

        $timA = DB::table('incident_teams')->where('incident_id', $a)->value('id');
        $this->actingAs($user)->post("/staf/laporan/{$a}/tim/{$timA}/tiba")->assertSessionHasNoErrors();
        $this->actingAs($user)->post("/staf/laporan/{$b}/tim/berangkat")->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('incident_teams')->where('incident_id', $b)->count());
    }

    public function test_batal_berangkat_membebaskan_pimpinan_dan_label_berikutnya_berlanjut(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $user = $this->responder($this->medis);

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/berangkat")->assertSessionHasNoErrors();
        $tim = DB::table('incident_teams')->where('incident_id', $id)->value('id');

        $this->actingAs($user)
            ->post("/staf/laporan/{$id}/tim/{$tim}/batal", ['alasan' => 'salah tekan'])
            ->assertSessionHasNoErrors();

        $batal = DB::table('incident_teams')->where('id', $tim)->first();
        $this->assertNotNull($batal->stopped_at);
        $this->assertSame('salah tekan', $batal->stopped_reason);
        $this->assertDatabaseHas('incident_logs', ['incident_id' => $id, 'action' => 'tim_batal']);

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/berangkat")->assertSessionHasNoErrors();

        $this->assertSame('Tim 2', DB::table('incident_teams')->where('incident_id', $id)->whereNull('stopped_at')->value('label'));
    }

    public function test_tiba_tim_instansi_utama_mengubah_status_menjadi_ditangani(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis, 'utama');
        $user = $this->responder($this->medis);

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/berangkat")->assertSessionHasNoErrors();
        $tim = DB::table('incident_teams')->where('incident_id', $id)->value('id');

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/{$tim}/tiba")->assertSessionHasNoErrors();

        $this->assertSame('ditangani', DB::table('incidents')->where('id', $id)->value('status'));

        $baris = DB::table('incident_teams')->where('id', $tim)->first();
        $this->assertNotNull($baris->arrived_at);
        $this->assertSame('responder', $baris->arrived_source);
        $this->assertDatabaseHas('incident_logs', ['incident_id' => $id, 'action' => 'tim_tiba']);
        $this->assertDatabaseHas('incident_logs', ['incident_id' => $id, 'action' => 'ubah_status', 'to_status' => 'ditangani']);
    }

    public function test_tiba_tim_pendukung_tidak_mengubah_status(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis, 'utama');
        $this->tugaskan($id, $this->damkar, 'pendukung');
        $user = $this->responder($this->damkar);

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/berangkat")->assertSessionHasNoErrors();
        $tim = DB::table('incident_teams')->where('incident_id', $id)->value('id');
        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/{$tim}/tiba")->assertSessionHasNoErrors();

        $this->assertSame('ditugaskan', DB::table('incidents')->where('id', $id)->value('status'));
        $this->assertNotNull(DB::table('incident_teams')->where('id', $tim)->value('arrived_at'));
    }

    public function test_responder_lain_tidak_bisa_menandai_tiba_tim_orang_lain(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $pertama = $this->responder($this->medis, 'Pimpinan Satu');
        $kedua = $this->responder($this->medis, 'Pimpinan Dua');

        $this->actingAs($pertama)->post("/staf/laporan/{$id}/tim/berangkat")->assertSessionHasNoErrors();
        $tim = DB::table('incident_teams')->where('incident_id', $id)->value('id');

        $this->actingAs($kedua)
            ->post("/staf/laporan/{$id}/tim/{$tim}/tiba")
            ->assertSessionHasErrors('aksi');

        $this->assertNull(DB::table('incident_teams')->where('id', $tim)->value('arrived_at'));
        $this->assertSame('ditugaskan', DB::table('incidents')->where('id', $id)->value('status'));
    }

    public function test_dispatcher_mencatat_berangkat_atas_nama_tim_dengan_waktu_dan_sumber(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);

        $this->actingAs($this->dispatcher())
            ->post("/staf/laporan/{$id}/tim/berangkat", [
                'agency_id' => $this->medis,
                'label' => 'Ambulans 1',
                'catatan' => 'via radio',
                'menit_lalu' => 5,
            ])
            ->assertSessionHasNoErrors();

        $tim = DB::table('incident_teams')->where('incident_id', $id)->first();

        $this->assertSame('dispatcher', $tim->departed_source);
        $this->assertNull($tim->leader_user_id);
        $this->assertSame('Ambulans 1', $tim->label);
        $this->assertSame('via radio', $tim->departed_note);

        $selisih = now()->getTimestamp() - Carbon::parse($tim->departed_at)->getTimestamp();
        $this->assertGreaterThanOrEqual(295, $selisih);
        $this->assertLessThanOrEqual(320, $selisih);

        $log = DB::table('incident_logs')->where('incident_id', $id)->where('action', 'tim_berangkat')->value('note');
        $this->assertStringContainsString('dicatat dispatcher: via radio', $log);
    }

    public function test_dispatcher_hanya_boleh_memilih_instansi_yang_ditugaskan(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $dispatcher = $this->dispatcher();

        $this->actingAs($dispatcher)
            ->post("/staf/laporan/{$id}/tim/berangkat", ['agency_id' => $this->damkar])
            ->assertSessionHasErrors('aksi');

        $this->actingAs($dispatcher)
            ->post("/staf/laporan/{$id}/tim/berangkat", [])
            ->assertSessionHasErrors('aksi');

        $this->assertDatabaseCount('incident_teams', 0);
    }

    public function test_waktu_mundur_tidak_boleh_sebelum_laporan_masuk(): void
    {
        $id = $this->buatLaporan('ditugaskan', now()->subMinutes(10)->format('Y-m-d H:i:s'));
        $this->tugaskan($id, $this->medis);

        $this->actingAs($this->dispatcher())
            ->post("/staf/laporan/{$id}/tim/berangkat", ['agency_id' => $this->medis, 'menit_lalu' => 60])
            ->assertSessionHasErrors('aksi');

        $this->assertDatabaseCount('incident_teams', 0);
    }

    public function test_waktu_tiba_tidak_boleh_sebelum_waktu_berangkat(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $dispatcher = $this->dispatcher();

        $this->actingAs($dispatcher)
            ->post("/staf/laporan/{$id}/tim/berangkat", ['agency_id' => $this->medis, 'menit_lalu' => 5])
            ->assertSessionHasNoErrors();
        $tim = DB::table('incident_teams')->where('incident_id', $id)->value('id');

        $this->actingAs($dispatcher)
            ->post("/staf/laporan/{$id}/tim/{$tim}/tiba", ['menit_lalu' => 30])
            ->assertSessionHasErrors('aksi');

        $this->assertNull(DB::table('incident_teams')->where('id', $tim)->value('arrived_at'));
    }

    public function test_kedatangan_hanya_bisa_dicatat_sekali(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $user = $this->responder($this->medis);

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/berangkat");
        $tim = DB::table('incident_teams')->where('incident_id', $id)->value('id');

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/{$tim}/tiba")->assertSessionHasNoErrors();
        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/{$tim}/tiba")->assertSessionHasErrors('aksi');
    }

    public function test_laporan_ditutup_menolak_berangkat_dan_tiba(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $user = $this->responder($this->medis);

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/berangkat");
        $tim = DB::table('incident_teams')->where('incident_id', $id)->value('id');

        DB::table('incidents')->where('id', $id)->update(['status' => 'selesai']);

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/{$tim}/tiba")->assertSessionHasErrors('aksi');
        $this->actingAs($this->responder($this->medis, 'Pimpinan Lain'))
            ->post("/staf/laporan/{$id}/tim/berangkat")
            ->assertSessionHasErrors('aksi');

        $this->assertNull(DB::table('incident_teams')->where('id', $tim)->value('arrived_at'));
        $this->assertSame(1, DB::table('incident_teams')->where('incident_id', $id)->count());
    }

    public function test_panel_responder_menampilkan_berangkat_lalu_tiba(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $user = $this->responder($this->medis);

        $this->actingAs($user)
            ->get("/staf/laporan/{$id}")
            ->assertOk()
            ->assertSee('Perjalanan tim')
            ->assertSee('<button type="submit">Berangkat</button>', false)
            ->assertSee('Posisi Anda tidak dikirim')
            ->assertDontSee('Catat berangkat');

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/berangkat");

        $this->actingAs($user)
            ->get("/staf/laporan/{$id}")
            ->assertOk()
            ->assertSee('Tiba di lokasi')
            ->assertSee('sedang menuju lokasi')
            ->assertDontSee('<button type="submit">Berangkat</button>', false);
    }

    public function test_nama_pimpinan_hanya_terlihat_oleh_dispatcher(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis, 'utama');
        $this->tugaskan($id, $this->damkar, 'pendukung');
        $pimpinan = $this->responder($this->medis, 'Pimpinan Rahasia');
        $lain = $this->responder($this->damkar, 'Responder Damkar');

        $this->actingAs($pimpinan)->post("/staf/laporan/{$id}/tim/berangkat")->assertSessionHasNoErrors();

        $this->actingAs($this->dispatcher())
            ->get("/staf/laporan/{$id}")
            ->assertOk()
            ->assertSee('Pimpinan Rahasia')
            ->assertSee('Catat berangkat');

        $this->actingAs($lain)
            ->get("/staf/laporan/{$id}")
            ->assertOk()
            ->assertSee('Tim 1')
            ->assertDontSee('Pimpinan Rahasia');
    }

    public function test_waktu_perjalanan_dihitung_di_statistik(): void
    {
        $dasar = '2026-12-01 10:00:00';

        $satu = $this->buatLaporan('ditangani');
        $this->buatTim($satu, $dasar, '2026-12-01 10:05:00');
        $this->buatTim($satu, $dasar, '2026-12-01 10:10:00');
        $this->buatTim($satu, $dasar, null, '2026-12-01 10:01:00');

        $terbuka = $this->buatLaporan('ditugaskan');
        $this->buatTim($terbuka, $dasar);

        $ditutup = $this->buatLaporan('selesai');
        $this->buatTim($ditutup, $dasar);

        $ditandai = $this->buatLaporan('ditangani');
        DB::table('incidents')->where('id', $ditandai)->update(['flag_reason' => 'sengaja_palsu']);
        $this->buatTim($ditandai, $dasar, '2026-12-02 10:00:00');

        $travel = app(IncidentStatistics::class)->summary()['travel'];

        $this->assertSame(2, $travel['count']);
        $this->assertSame(1, $travel['pending']);
        $this->assertSame(450.0, $travel['median']);
        $this->assertSame(450, $travel['mean']);
        $this->assertSame(300, $travel['min']);
        $this->assertSame(600, $travel['max']);
    }

    public function test_halaman_statistik_menampilkan_kartu_perjalanan(): void
    {
        $id = $this->buatLaporan('ditangani');
        $this->buatTim($id, '2026-12-01 10:00:00', '2026-12-01 10:07:30');

        $this->actingAs($this->dispatcher())
            ->get('/statistik')
            ->assertOk()
            ->assertSee('Waktu perjalanan tim')
            ->assertSee('7 mnt 30 dtk');
    }

    public function test_berangkat_dan_tiba_menyiarkan_event(): void
    {
        Event::fake([IncidentUpdated::class]);

        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $user = $this->responder($this->medis);

        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/berangkat");
        $tim = DB::table('incident_teams')->where('incident_id', $id)->value('id');
        $this->actingAs($user)->post("/staf/laporan/{$id}/tim/{$tim}/tiba");

        Event::assertDispatched(IncidentUpdated::class, fn ($e) => $e->incidentId === $id);
    }

    public function test_gagal_siaran_tidak_menggagalkan_pencatatan(): void
    {
        Event::listen(IncidentUpdated::class, function () {
            throw new \RuntimeException('Reverb mati (simulasi)');
        });

        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);

        $this->actingAs($this->responder($this->medis))
            ->post("/staf/laporan/{$id}/tim/berangkat")
            ->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('incident_teams')->where('incident_id', $id)->count());
    }

    public function test_tamu_dan_warga_tidak_bisa_mengakses_rute_tim(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);

        $this->post("/staf/laporan/{$id}/tim/berangkat")->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create(['role' => 'warga']))
            ->post("/staf/laporan/{$id}/tim/berangkat")
            ->assertForbidden();

        $this->assertDatabaseCount('incident_teams', 0);
    }

    public function test_skema_incident_teams_lengkap(): void
    {
        $this->assertTrue(Schema::hasColumns('incident_teams', [
            'incident_id', 'agency_id', 'leader_user_id', 'label',
            'departed_at', 'departed_source', 'departed_note', 'departed_by',
            'arrived_at', 'arrived_source', 'arrived_note', 'arrived_by',
            'stopped_at', 'stopped_reason',
        ]));
    }

    public function test_label_ganda_pada_instansi_yang_sama_ditolak(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);

        $this->actingAs($this->responder($this->medis, 'Pimpinan A'))
            ->post("/staf/laporan/{$id}/tim/berangkat", ['label' => 'Alfa'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->responder($this->medis, 'Pimpinan B'))
            ->post("/staf/laporan/{$id}/tim/berangkat", ['label' => 'alfa'])
            ->assertSessionHasErrors('aksi');

        $this->assertSame(1, DB::table('incident_teams')->where('incident_id', $id)->count());
    }

    public function test_gladi_reset_ikut_menghapus_tim(): void
    {
        $id = $this->buatLaporan();
        $this->tugaskan($id, $this->medis);
        $this->buatTim($id, '2026-12-01 10:00:00');

        $this->artisan('gladi:reset', ['--yakin' => true])->assertExitCode(0);

        $this->assertDatabaseCount('incidents', 0);
        $this->assertDatabaseCount('incident_teams', 0);
    }
}
