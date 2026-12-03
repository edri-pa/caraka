<?php

namespace Tests\Feature;

use App\Console\Commands\ExportDrillData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DrillExportTeamsTest extends TestCase
{
    use RefreshDatabase;

    private const DASAR = '2026-10-20 10:00:00';

    private array $berkas = [];

    private int $kategori;

    private int $instansi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kategori = DB::table('categories')->insertGetId([
            'name' => 'Kebakaran', 'slug' => 'kebakaran', 'base_priority' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->instansi = DB::table('agencies')->insertGetId([
            'name' => 'Instansi Uji', 'type' => 'medis', 'is_demo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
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

    private function buatLaporan(): int
    {
        return DB::table('incidents')->insertGetId([
            'category_id' => $this->kategori,
            'reference' => strtoupper(substr(md5(uniqid('', true)), 0, 10)),
            'location' => null,
            'location_source' => 'manual',
            'status' => 'ditangani',
            'reported_at' => self::DASAR,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function buatTim(int $laporan, int $berangkat, ?int $tiba = null, bool $batal = false, string $label = 'Tim Uji', ?int $pimpinan = null): void
    {
        $dasar = strtotime(self::DASAR);

        DB::table('incident_teams')->insert([
            'incident_id' => $laporan,
            'agency_id' => $this->instansi,
            'leader_user_id' => $pimpinan,
            'label' => $label.' '.uniqid(),
            'departed_at' => date('Y-m-d H:i:s', $dasar + $berangkat),
            'departed_source' => 'dispatcher',
            'arrived_at' => $tiba === null ? null : date('Y-m-d H:i:s', $dasar + $tiba),
            'arrived_source' => $tiba === null ? null : 'dispatcher',
            'stopped_at' => $batal ? date('Y-m-d H:i:s', $dasar + 5) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function ekspor(): array
    {
        $dasar = tempnam(sys_get_temp_dir(), 'ekspor');
        $path = $dasar.'.csv';
        $this->berkas = array_merge($this->berkas, [$dasar, $path]);

        $this->artisan('gladi:ekspor', ['--berkas' => $path])->assertExitCode(0);

        $isi = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path));
        $baris = array_map(
            fn ($b) => str_getcsv($b, ',', '"', ''),
            array_values(array_filter(explode("\n", trim($isi))))
        );

        return ['isi' => $isi, 'baris' => $baris, 'kolom' => array_flip($baris[0])];
    }

    public function test_judul_kolom_tim_berada_di_akhir(): void
    {
        $this->assertSame(
            ['jumlah_tim', 'detik_berangkat', 'detik_tiba', 'detik_perjalanan'],
            array_slice(ExportDrillData::HEADER, -4)
        );

        $this->assertSame(ExportDrillData::HEADER, $this->ekspor()['baris'][0]);
    }

    public function test_menghitung_tim_pertama_berangkat_dan_tiba_serta_perjalanan_tercepat(): void
    {
        $id = $this->buatLaporan();
        $this->buatTim($id, 120, 420);
        $this->buatTim($id, 90, 600);

        $hasil = $this->ekspor();
        $baris = $hasil['baris'][1];
        $k = $hasil['kolom'];

        $this->assertSame('2', $baris[$k['jumlah_tim']]);
        $this->assertSame('90', $baris[$k['detik_berangkat']]);
        $this->assertSame('420', $baris[$k['detik_tiba']]);
        $this->assertSame('300', $baris[$k['detik_perjalanan']]);
    }

    public function test_tim_yang_dibatalkan_tidak_dihitung(): void
    {
        $id = $this->buatLaporan();
        $this->buatTim($id, 120, 420);
        $this->buatTim($id, 10, null, true);

        $hasil = $this->ekspor();
        $baris = $hasil['baris'][1];
        $k = $hasil['kolom'];

        $this->assertSame('1', $baris[$k['jumlah_tim']]);
        $this->assertSame('120', $baris[$k['detik_berangkat']]);
    }

    public function test_laporan_tanpa_tim_bernilai_nol_dan_kolom_kosong(): void
    {
        $this->buatLaporan();

        $hasil = $this->ekspor();
        $baris = $hasil['baris'][1];
        $k = $hasil['kolom'];

        $this->assertSame('0', $baris[$k['jumlah_tim']]);
        $this->assertSame('', $baris[$k['detik_berangkat']]);
        $this->assertSame('', $baris[$k['detik_tiba']]);
        $this->assertSame('', $baris[$k['detik_perjalanan']]);
    }

    public function test_tim_yang_belum_tiba_mengosongkan_tiba_dan_perjalanan(): void
    {
        $id = $this->buatLaporan();
        $this->buatTim($id, 60);

        $hasil = $this->ekspor();
        $baris = $hasil['baris'][1];
        $k = $hasil['kolom'];

        $this->assertSame('1', $baris[$k['jumlah_tim']]);
        $this->assertSame('60', $baris[$k['detik_berangkat']]);
        $this->assertSame('', $baris[$k['detik_tiba']]);
        $this->assertSame('', $baris[$k['detik_perjalanan']]);
    }

    public function test_selisih_negatif_dikosongkan(): void
    {
        $id = $this->buatLaporan();
        $this->buatTim($id, -30, -10);

        $hasil = $this->ekspor();
        $baris = $hasil['baris'][1];
        $k = $hasil['kolom'];

        $this->assertSame('1', $baris[$k['jumlah_tim']]);
        $this->assertSame('', $baris[$k['detik_berangkat']]);
        $this->assertSame('', $baris[$k['detik_tiba']]);
        $this->assertSame('20', $baris[$k['detik_perjalanan']]);
    }

    public function test_label_dan_nama_pimpinan_tidak_masuk_ekspor(): void
    {
        $pimpinan = \App\Models\User::factory()->create(['role' => 'responder', 'agency_id' => $this->instansi, 'name' => 'Pimpinan Rahasia']);
        $id = $this->buatLaporan();
        $this->buatTim($id, 100, 300, false, 'Label Rahasia', $pimpinan->id);

        $isi = $this->ekspor()['isi'];

        $this->assertStringNotContainsString('Label Rahasia', $isi);
        $this->assertStringNotContainsString('Pimpinan Rahasia', $isi);
        $this->assertStringNotContainsString($pimpinan->email, $isi);
    }
}
