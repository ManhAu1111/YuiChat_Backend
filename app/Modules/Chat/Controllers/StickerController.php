<?php

namespace App\Modules\Chat\Controllers;

use App\Http\Controllers\Controller;
use App\Models\StickerPack;
use Illuminate\Http\Request;

class StickerController extends Controller
{
    /**
     * Lấy danh sách toàn bộ gói sticker đang kích hoạt kèm danh sách sticker con.
     */
    public function index(Request $request)
    {
        $packs = StickerPack::where('is_active', true)
            ->with('stickers')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json($packs);
    }
}
