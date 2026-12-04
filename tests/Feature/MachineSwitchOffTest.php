<?php

namespace Tests\Feature;

use App\Filament\Resources\MachineResource\Pages\ListMachines;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 2026-12-05: «اعمل الزرار اللي بيقفل المكنه» - switched off, not deleted */
class MachineSwitchOffTest extends TestCase
{
    use RefreshDatabase;

    public function test_models_are_switched_off_and_on_from_the_list(): void
    {
        $this->actingAs(Staff::create(['name' => 'El Hawi', 'email' => 'h@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]), 'filament');
        $brand = DB::table('brands')->insertGetId(['name' => 'تروسيكلات', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $ids = collect(['Cmg tiger', 'G- Max'])->map(fn ($n) => DB::table('machines')->insertGetId(['name' => $n, 'brand_id' => $brand, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]));

        Livewire::test(ListMachines::class)->callTableBulkAction('switchOff', $ids->all());
        $this->assertSame(0, Machine::whereIn('id', $ids)->where('is_active', true)->count());

        Livewire::test(ListMachines::class)->callTableBulkAction('switchOn', [$ids[0]]);
        $this->assertTrue(Machine::find($ids[0])->is_active);
    }
}
