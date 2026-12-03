<?php

namespace Tests\Feature;

use Tests\TestCase;

class PrivacyTeamTextTest extends TestCase
{
    public function test_kebijakan_menyebut_lokasi_petugas_tidak_dikumpulkan(): void
    {
        // Pada T2 (pengiriman posisi) kalimat ini harus diganti, dan tes ini ikut diperbarui.
        $this->get('/privasi')
            ->assertOk()
            ->assertSee('waktu keberangkatan dan kedatangan tim')
            ->assertSee('Lokasi petugas tidak dikumpulkan');
    }

    public function test_kebijakan_menyebut_nama_petugas_di_riwayat_hanya_untuk_dispatcher_dan_admin(): void
    {
        $this->get('/privasi')
            ->assertOk()
            ->assertSee('nama petugas hanya kepada dispatcher dan admin')
            ->assertSee('peran dan instansi petugas lain');
    }
}
