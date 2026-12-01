<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StatusPageContrastTest extends TestCase
{
    use RefreshDatabase;

    private function css(): string
    {
        return file_get_contents(public_path('css/caraka.css'));
    }

    private function luminansi(string $hex): float
    {
        $kanal = array_map(fn ($c) => hexdec($c) / 255, str_split(ltrim($hex, '#'), 2));
        $linear = array_map(fn ($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $kanal);

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    private function kontras(string $a, string $b): float
    {
        $la = $this->luminansi($a);
        $lb = $this->luminansi($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    public function test_label_dt_halaman_warga_terbaca_di_atas_merah(): void
    {
        $css = $this->css();

        $this->assertSame(1, preg_match('/body\.caraka:not\(\.staf\) dt\{color:(#[0-9a-fA-F]{6})\}/', $css, $dt), 'Aturan warna dt untuk halaman warga tidak ditemukan.');
        $this->assertSame(1, preg_match('/--m700:(#[0-9a-fA-F]{6})/', $css, $m700));
        $this->assertSame(1, preg_match('/--m800:(#[0-9a-fA-F]{6})/', $css, $m800));

        $this->assertGreaterThanOrEqual(4.5, $this->kontras($dt[1], $m700[1]), 'label di atas merah terang');
        $this->assertGreaterThanOrEqual(4.5, $this->kontras($dt[1], $m800[1]), 'label di atas merah tua');
    }

    public function test_halaman_status_memuat_label_dan_tema(): void
    {
        $kategori = DB::table('categories')->insertGetId([
            'name' => 'Uji', 'slug' => 'uji', 'base_priority' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('incidents')->insert([
            'category_id' => $kategori,
            'reference' => 'ABCDE23456',
            'location' => null,
            'location_source' => 'manual',
            'status' => 'baru',
            'reported_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->get('/lapor/ABCDE23456')
            ->assertOk()
            ->assertSee('<dt>Status</dt>', false)
            ->assertSee('<dt>Jenis kejadian</dt>', false)
            ->assertSee('css/caraka.css', false)
            ->assertSee('class="caraka"', false);
    }

    public function test_label_dt_halaman_petugas_tetap_memakai_warna_untuk_permukaan_putih(): void
    {
        $this->assertStringContainsString('body.caraka.staf dt', $this->css());
    }
}
