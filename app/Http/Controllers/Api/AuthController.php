<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Customer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use App\Models\Prisoner;

class AuthController extends Controller
{
    public function register(Request $request)
{
    $validator = Validator::make($request->all(), [
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'email', 'unique:customers,email'],
        'password' => ['required', 'min:6', 'confirmed'],
    ], [
        'name.required' => 'Vui lòng nhập họ tên',
        'email.required' => 'Vui lòng nhập email',
        'email.email' => 'Email không đúng định dạng',
        'email.unique' => 'Email đã được sử dụng',
        'password.required' => 'Vui lòng nhập mật khẩu',
        'password.min' => 'Mật khẩu tối thiểu 6 ký tự',
        'password.confirmed' => 'Xác nhận mật khẩu không khớp',
    ]);

    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'message' => 'Dữ liệu không hợp lệ',
            'errors' => $validator->errors(),
        ], 422);
    }

    $customer = Customer::create([
        'name' => $request->name,
        'email' => $request->email,
        'password' => Hash::make($request->password),
        'is_active' => true,
    ]);

    $token = $customer->createToken('customer-token')->plainTextToken;

    return response()->json([
        'success' => true,
        'message' => 'Đăng ký thành công',
        'token' => $token,
        'customer' => $customer,
    ], 201);
}

    public function login(Request $request)
    {
       
        // Ép kiểu chuỗi cho mọi credential đầu vào (chặn type-juggling kiểu CVE-2026-114509).
        $request->validate([
            'access_token' => ['required', 'string', 'max:2048'],
            'phoneToken' => ['nullable', 'string', 'max:2048'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        $zaloToken = (string) $request->input('access_token');
        $name = $request->input('name');
        $phoneToken = (string) $request->input('phoneToken', '');

        // KHÔNG hard-code secret trong code. Đặt ZALO_APP_SECRET trong .env.
        $secretKey = config('services.zalo.app_secret');
        if (! is_string($secretKey) || $secretKey === '') {
            \Log::critical('ZALO_APP_SECRET chưa được cấu hình.');
            return response()->json(['message' => 'Hệ thống đăng nhập chưa sẵn sàng.'], 503);
        }
        // Call Zalo API lấy profile
        $proof = hash_hmac(
            'sha256',
            $zaloToken,
            $secretKey
        );
        $profile = Http::timeout(10)->get(
            'https://graph.zalo.me/v2.0/me',
            [
                'access_token' => $zaloToken,
                'appsecret_proof' => $proof,
            ]
        )->json();

        if (!isset($profile['id'])) {
            return response()->json([
                'message' => 'Access token không hợp lệ.'
            ], 401);
        }

        $phoneResponse = Http::timeout(10)->withHeaders([
            'access_token' => $zaloToken,
            'code' => $phoneToken,
            'secret_key' => $secretKey,
        ])->get('https://graph.zalo.me/v2.0/me/info');

        if ($phoneResponse->failed()) {
            // Không trả body lỗi của Zalo ra ngoài (có thể lộ thông tin), chỉ ghi log.
            \Log::warning('Zalo phone API error', ['status' => $phoneResponse->status()]);
            return response()->json(['message' => 'Không lấy được số điện thoại từ Zalo.'], 502);
        }

        $phone = $phoneResponse->json('data.number');

        $phoneInPrisoner = false;

        if ($phone) {
            $phoneInPrisoner = Prisoner::hasRelativePhone($phone);
        }

            $customer = Customer::firstOrNew([
                'zalo_id' => $profile['id'],
            ]);

            // Chỉ set role + kích hoạt khi tạo Customer mới.
            // (Trước đây mỗi lần login đều set is_active = 1 => tài khoản bị admin khóa tự mở lại.)
            if (!$customer->exists) {
                $customer->role = 'CUSTOMER';
                $customer->is_active = 1;
            }

            $customer->name = $profile['name'] ?? $name ?? null;

            if ($phone) {
                $customer->phone = $phone;
            }

            $customer->save();

        if (!$customer->is_active) {
            return response()->json([
                'message' => 'Tài khoản của bạn đã bị khóa. Vui lòng liên hệ quản trị viên.'
            ], 403);
        }

        $token = $customer->createToken('miniapp')->plainTextToken;

        return response()->json([
            'token' => $token,
            'customer' => $customer,
            'phoneInPrisoner' => $phoneInPrisoner
        ]);
    }

    public function logout(Request $request)
    {
        $user = $request->user();

        if ($user && $user->currentAccessToken()) {
            $user->currentAccessToken()->delete();
        }

        return response()->json([
            'message' => 'Đăng xuất thành công.'
        ]);
    }

    public function info(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'user' => $user,
        ]);
    }
}
