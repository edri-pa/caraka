<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HistoryPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private int $laporan;

    private User $dispatcher;

    private User $pimpinan;

    private User $pelihat;

    protected function setUp(): void
    {
        parent::setUp();

        $kategori = DB::table('categories')->insertGetId([
            'name' => 'Uji', 'slug' => 'uji', 'base_priority' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $medis = DB::table('agencies')->insertGetId([
            'name' => 'Instansi medis', 'type' => 'medis', 'is_demo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $damkar = DB::table('agencies')->insertGetId([
            'name' => 'Instansi damkar', 'type' => 'damkar', 'is_demo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->laporan = DB::table('incidents')->insertGetId([
            'category_id' => $kategori,
            'reference' => 'ABCDE23456',
            'location' => null,
            'location_source' => 'manual',
            'status' => 'ditugaskan',
            'reported_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([[$medis, 'utama'], [$damkar, 'pendukung']] as [$instansi, $peran]) {
            DB::table('incident_agencies')->insert([
                'incident_id' => $this->laporan, 'agency_id' => $instansi, 'role' => $peran, 'assigned_at' => now(),
            ]);
        }

        $this->dispatcher = User::factory()->create(['role' => 'dispatcher', 'name' => 'Dispatcher Rahasia']);
        $this->pimpinan = User::factory()->create(['role' => 'responder', 'agency_id' => $medis, 'name' => 'Pimpinan Rahasia']);
        $this->pelihat = User::factory()->create(['role' => 'responder', 'agency_id' => $damkar, 'name' => 'Responder Damkar']);

        foreach ([
            [null, 'dilaporkan'],
            [$this->dispatcher->id, 'ubah_status'],
            [$this->pimpinan->id, 'tim_berangkat'],
            [$this->pelihat->id, 'tim_berangkat'],
        ] as [$pelaku, $aksi]) {
            DB::table('incident_logs')->insert([
                'incident_id' => $this->laporan,
                'user_id' => $pelaku,
                'action' => $aksi,
                'from_status' => 'ditugaskan',
                'to_status' => 'ditugaskan',
                'note' => 'catatan uji',
                'created_at' => now(),
            ]);
        }
    }

    public function test_dispatcher_dan_admin_melihat_nama_pelaku(): void
    {
        foreach ([$this->dispatcher, User::factory()->create(['role' => 'admin'])] as $pengguna) {
            $this->actingAs($pengguna)
                ->get("/staf/laporan/{$this->laporan}")
                ->assertOk()
                ->assertSee('Dispatcher Rahasia')
                ->assertSee('Pimpinan Rahasia');
        }
    }

    public function test_responder_tidak_melihat_nama_petugas_lain(): void
    {
        $this->actingAs($this->pelihat)
            ->get("/staf/laporan/{$this->laporan}")
            ->assertOk()
            ->assertDontSee('Dispatcher Rahasia')
            ->assertDontSee('Pimpinan Rahasia');
    }

    public function test_responder_melihat_anda_peran_dan_instansi_serta_sistem(): void
    {
        $html = $this->actingAs($this->pelihat)
            ->get("/staf/laporan/{$this->laporan}")
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<td>\s*Anda\s*<\/td>/', $html);
        $this->assertMatchesRegularExpression('/<td>\s*Responder, Instansi medis\s*<\/td>/', $html);
        $this->assertMatchesRegularExpression('/<td>\s*Dispatcher\s*<\/td>/', $html);
        $this->assertMatchesRegularExpression('/<td>\s*Sistem\s*<\/td>/', $html);
    }

    public function test_nama_responder_sendiri_tidak_ditulis_di_riwayatnya_sendiri(): void
    {
        $html = $this->actingAs($this->pelihat)
            ->get("/staf/laporan/{$this->laporan}")
            ->assertOk()
            ->getContent();

        $this->assertSame(0, preg_match('/<td>\s*Responder Damkar\s*<\/td>/', $html));
    }
}
