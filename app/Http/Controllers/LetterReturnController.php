<?php

namespace App\Http\Controllers;

use App\Models\InventoryItem;
use App\Models\Letter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LetterReturnController extends Controller
{
    public function store(Request $request, Letter $letter)
    {
        $user = auth()->user();

        $isSuperAdmin = \App\Support\Access::full(\App\Filament\Resources\LetterResource::class, $user);

        if (! $isSuperAdmin) {
            return back()->with(
                'error',
                'لا يمكن تنفيذ المرتجع. محتاج صلاحية كاملة على الجوابات.'
            );
        }

        DB::transaction(function () use ($letter) {
            // Owner 2026-11-26: the sold row is the sale that was returned - it no longer counts as one.
            InventoryItem::query()
                ->when($letter->inventory_item_id,
                    fn ($q) => $q->whereKey($letter->inventory_item_id),
                    fn ($q) => $q->where('chassis_number', $letter->chassis_number)->where('engine_number', $letter->engine_number)->latest('id')->limit(1))
                ->whereNotNull('sold_at')->whereNull('returned_at')
                ->update(['returned_at' => now()]);

            // The machine goes back to stock as a clean piece: the returned buyer and money stay on the returned row only.
            InventoryItem::create([
                'inventory_id'      => $letter->inventory_id,
                'chassis_image'     => $letter->chassis_image,
                'engine_image'      => $letter->engine_image,
                'color'             => $letter->color,
                'chassis_number'    => $letter->chassis_number,
                'engine_number'     => $letter->engine_number,
            ]);

            $letter->delete();
        });

        return back()->with('success', 'تم عمل المرتجع بنجاح');
    }
}
