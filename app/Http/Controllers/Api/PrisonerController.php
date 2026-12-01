<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Prisoner;

class PrisonerController extends Controller
{
    private const COLUMNS = ['id', 'username', 'prisoner_code', 'prisoner_sex', 'is_allow_visit', 'to'];

    /**
     * - GATE (cán bộ cổng): trả toàn bộ danh sách.
     * - CUSTOMER / NEW: chỉ trả các phạm nhân có SĐT của tài khoản trong danh sách thân nhân.
     * Không bao giờ trả số điện thoại / địa chỉ / ngày sinh.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Prisoner::published()->orderBy('id', 'desc');

        if ($user->role === 'GATE') {
            return response()->json(
                $query->get(self::COLUMNS)->makeHidden(['translations', 'slugs'])
            );
        }

        $phone = preg_replace('/^84/', '0', (string) $user->phone);
        $digits = substr(preg_replace('/\D/', '', $phone), -9);
        if (strlen($digits) < 9) {
            return response()->json([]);
        }

        $prisoners = $query
            ->where('phones', 'like', '%' . $digits . '%')
            ->get([...self::COLUMNS, 'phones'])
            ->filter(fn (Prisoner $prisoner) => $prisoner->hasPhone($phone))
            ->values()
            ->makeHidden(['phones', 'translations', 'slugs']);

        return response()->json($prisoners);
    }
}
