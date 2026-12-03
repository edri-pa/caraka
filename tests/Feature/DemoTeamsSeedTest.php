<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\IncidentStatistics;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DemoTeamsSeedTest extends TestCase
{
    use RefreshDatabase;

    private array $berkas = [];

    protected function setUp(): void
    {
        parent::setUp();

        $induk = DB::table('categories')->insertGetId([
            'name' => 'Bencana alam', 'slug' => 'bencana-alam', 'base_priority' => 4,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([
            ['Kecelakaan lalu lintas', 'kecelakaan-lalu-lintas', 4, null],
            ['Kebakaran', 'kebakaran', 5, null],
            ['Tanah longsor', 'longsor', 4, $induk],
            ['Medis', 'medis', 5, null],
            ['Kriminal', 'kriminal', 3, null],
            ['Lainnya', 'lainnya', 2, null],
        ] as [$nama, $slug, $prioritas, $parent]) {
            DB::table('categories')->insert([
                'parent_id' => $parent, 'name' => $nama, 'slug' => $slug, 'base_priority' => $prioritas,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach (['medis', 'damkar', 'polisi', 'bpbd'] as $jenis) {
            DB::table('agencies')->insert([
                'name' => 'Instansi '.$jenis, 'type' => $jenis, 'is_demo' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('districts')->insert(['name' => 'Kecamatan Uji', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        foreach ($this->berkas as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    private function idDemo(string $referensi): int
    {
        return (int) DB::table('incidents')->where('reference', $referensi)->value('id');
    }

    public function test_demo_isi_membuat_empat_tim_fiktif_tanpa_pimpinan_akun(): void
    {
        $this->artisan('demo:isi')->assertExitCode(0);

        $this->assertDatabaseCount('incident_teams', 4);

        foreach (DB::table('incident_teams')->get() as $tim) {
            $this->assertNull($tim->leader_user_id);
            $this->assertSame('dispatcher', $tim->departed_source);
            $this->assertSame('DEMO (fiktif)', $tim->departed_note);
        }

        $this->assertEqualsCanonicalizing(
            ['Ambulans 1', 'Patroli 1', 'Damkar 1', 'Tim BPBD 1'],
            DB::table('incident_teams')->pluck('label')->all()
        );
    }

    public function test_waktu_tim_demo_masuk_akal_dan_satu_tim_masih_menuju_lokasi(): void
    {
        $this->artisan('demo:isi')->assertExitCode(0);

        $medis = DB::table('incident_teams')->where('label', 'Ambulans 1')->first();
        $bpbd = DB::table('incident_teams')->where('label', 'Tim BPBD 1')->first();

        $this->assertSame(290, Carbon::parse($medis->arrived_at)->getTimestamp() - Carbon::parse($medis->departed_at)->getTimestamp());
        $this->assertNull($bpbd->arrived_at);

        foreach (DB::table('incident_teams')->get() as $tim) {
            $dilaporkan = Carbon::parse(DB::table('incidents')->where('id', $tim->incident_id)->value('reported_at'))->getTimestamp();

            $this->assertGreaterThanOrEqual($dilaporkan, Carbon::parse($tim->departed_at)->getTimestamp());
            $this->assertLessThanOrEqual(now()->getTimestamp(), Carbon::parse($tim->departed_at)->getTimestamp());
        }
    }

    public function test_statistik_perjalanan_memuat_tim_demo(): void
    {
        $this->artisan('demo:isi')->assertExitCode(0);

        $travel = app(IncidentStatistics::class)->summary()['travel'];

        $this->assertSame(3, $travel['count']);
        $this->assertSame(1, $travel['pending']);
        $this->assertSame(330.0, $travel['median']);
        $this->assertSame(340, $travel['mean']);
        $this->assertSame(290, $travel['min']);
        $this->assertSame(400, $travel['max']);
    }

    public function test_opsi_hapus_menghapus_tim_demo_tetapi_tidak_tim_nyata(): void
    {
        $kategori = DB::table('categories')->value('id');
        $instansi = DB::table('agencies')->value('id');
        $nyata = DB::table('incidents')->insertGetId([
            'category_id' => $kategori, 'reference' => 'ABCDE23456', 'location' => null,
            'location_source' => 'manual', 'status' => 'ditugaskan', 'reported_at' => now()->subHour(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('incident_teams')->insert([
            'incident_id' => $nyata, 'agency_id' => $instansi, 'label' => 'Tim Nyata',
            'departed_at' => now()->subMinutes(30), 'departed_source' => 'responder',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('demo:isi')->assertExitCode(0);
        $this->assertDatabaseCount('incident_teams', 5);

        $this->artisan('demo:isi', ['--hapus' => true])->assertExitCode(0);

        $this->assertDatabaseCount('incident_teams', 1);
        $this->assertDatabaseHas('incident_teams', ['label' => 'Tim Nyata']);
    }

    public function test_opsi_ulang_tidak_menggandakan_tim(): void
    {
        $this->artisan('demo:isi')->assertExitCode(0);
        $this->artisan('demo:isi', ['--ulang' => true])->assertExitCode(0);

        $this->assertDatabaseCount('incident_teams', 4);
    }

    public function test_panel_detail_menampilkan_tim_demo_untuk_dispatcher(): void
    {
        $this->artisan('demo:isi')->assertExitCode(0);
        $id = $this->idDemo('DEMO000003');

        $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
            ->get("/staf/laporan/{$id}")
            ->assertOk()
            ->assertSee('Perjalanan tim')
            ->assertSee('Tim BPBD 1')
            ->assertSee('sedang menuju lokasi');
    }

    public function test_log_tim_demo_tercatat_tanpa_pelaku(): void
    {
        $this->artisan('demo:isi')->assertExitCode(0);

        $this->assertSame(4, DB::table('incident_logs')->where('action', 'tim_berangkat')->count());
        $this->assertSame(3, DB::table('incident_logs')->where('action', 'tim_tiba')->count());
        $this->assertSame(0, DB::table('incident_logs')->whereIn('action', ['tim_berangkat', 'tim_tiba'])->whereNotNull('user_id')->count());
    }

    public function test_ekspor_bukti_tetap_mengabaikan_laporan_demo_beserta_timnya(): void
    {
        $this->artisan('demo:isi')->assertExitCode(0);

        $dasar = tempnam(sys_get_temp_dir(), 'ekspor');
        $path = $dasar.'.csv';
        $this->berkas = [$dasar, $path];

        $this->artisan('gladi:ekspor', ['--berkas' => $path])->assertExitCode(0);

        $isi = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path)));

        $this->assertCount(1, explode("\n", $isi));
    }
}
