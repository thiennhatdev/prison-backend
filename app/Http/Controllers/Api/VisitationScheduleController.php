<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\VisitationSchedule;
use App\Models\Prisoner;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Illuminate\Support\Str;
use App\Enums\VisitGroupEnum;

class VisitationScheduleController extends Controller
{

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'prisoner_name' => 'required|string|max:255',
            'prisoner_code' => 'required|string|max:100',
            'pt' => ['required', \Illuminate\Validation\Rule::enum(\App\Enums\PtEnum::class)],
            'toPhamNhan' => ['required', \Illuminate\Validation\Rule::enum(\App\Enums\ToPhamNhanEnum::class)],
            'visitGroup' => ['nullable', \Illuminate\Validation\Rule::enum(VisitGroupEnum::class)],
            'childVisitGroup' => ['nullable', \Illuminate\Validation\Rule::enum(\App\Enums\ChildVisitGroupEnum::class)],
            'visitEndTime' => ['nullable', 'date_format:H:i'],
            'identification' => 'nullable|string|max:255',
            'reason' => 'nullable|string|max:1000',
            'prisoner_sex' => 'nullable|in:MALE,FEMALE',
            'prisoner_birthday' => 'nullable|string|max:50',
            'prisoner_address' => 'nullable|string|max:500',
            'relatives' => 'nullable|array|max:10',
            'relatives.*' => 'array',
            'relatives.*.username' => 'nullable|string|max:255',
            'relatives.*.cccd' => 'nullable|string|max:20',
            'relatives.*.phone' => 'nullable|string|max:20',
            'relatives.*.address' => 'nullable|string|max:500',
            'visitDate' => 'required|date',
            'visitTime' => ['required', 'date_format:H:i'],
            'count' => 'required|integer|min:1|max:5',
            // 'prisoner_id' => 'required|integer|exists:prisoners,id'
        ], [
            'count.integer' => 'count phải là số',
            'count.min' => 'count tối thiểu là 1',
            'count.max' => 'count tối đa là 5',
            'visitTime.date_format' => 'visitTime phải có định dạng HH:mm',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Dữ liệu không hợp lệ',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Không gửi visitGroup thì coi là thân thích (trước đây bỏ trống sẽ lách được giới hạn 1 lần/tháng).
        $visitGroup = $request->input('visitGroup') ?: VisitGroupEnum::INDIVIDUAL->value;

        $visitDate = Carbon::parse($request->visitDate);
        $today = Carbon::today();

        $visitDateTime = Carbon::parse(
            $request->visitDate . ' ' . $request->visitTime,
            'Asia/Ho_Chi_Minh'
        );

        $now = Carbon::now('Asia/Ho_Chi_Minh');

        if ($visitDateTime->lte($now->copy()->addMinutes(30))) {
            return response()->json([
                'success' => false,
                'message' => 'Vui lòng đăng ký trước giờ thăm ít nhất 30 phút'
            ], 422);

        }

        // 2. Không quá 2 tháng kể từ hôm nay
        if ($visitDate->gt($today->copy()->addMonths(2))) {
            return response()->json([
                'success' => false,
                'message' => 'Chỉ được đăng ký lịch trong vòng 2 tháng tới'
            ], 422);
        }

        // 3. Không được là Chủ nhật
        // if ($visitDate->isSunday()) {
        //     return response()->json([
        //         'success' => false,
        //         'message' => 'Không được đăng ký lịch thăm vào Chủ nhật'
        //     ], 422);
        // }

        $lastName = Str::of($request->prisoner_name)
            ->trim()
            ->afterLast(' ')
            ->toString();

        $candidates = Prisoner::query()
            ->where('prisoner_code', $request->prisoner_code)
            ->get()
            ->filter(function ($prisoner) use ($lastName) {
                $dbLastName = Str::of($prisoner->username)
                    ->trim()
                    ->afterLast(' ')
                    ->toString();

                return mb_strtolower($dbLastName) === mb_strtolower($lastName);
            });

        if ($candidates->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Không có phạm nhân trùng khớp.'
            ], 422);
        }

        // Thân thích: SĐT của tài khoản phải nằm trong danh sách SĐT thân nhân của CHÍNH phạm nhân này.
        if ($visitGroup === VisitGroupEnum::INDIVIDUAL->value) {
            $candidates = $candidates->filter(fn ($prisoner) => $prisoner->hasPhone($request->user()->phone));

            if ($candidates->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Số điện thoại của bạn không có trong danh sách thân nhân của phạm nhân này.'
                ], 403);
            }
        }

        $prisoner = $candidates->first();

        // 5. Mỗi phạm nhân chỉ được gặp 1 lần trong tháng
            
        $exists = VisitationSchedule::query()
            ->published()
            ->whereHas('prisoner', function ($query) use ($request, $lastName) {
                $query->where('prisoner_code', $request->prisoner_code)
                    ->whereRaw(
                        'LOWER(SUBSTRING_INDEX(TRIM(username), " ", -1)) = LOWER(?)',
                        [$lastName]
                    );
            })
            ->where('visitGroup', VisitGroupEnum::INDIVIDUAL->value)
            ->whereYear('visitDate', $visitDate->year)
            ->whereMonth('visitDate', $visitDate->month)
            ->exists();

        if ($exists 
            && $visitGroup === VisitGroupEnum::INDIVIDUAL->value
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Phạm nhân này đã có lịch thăm trong tháng'
            ], 422);
        }

        // $bookedCount = VisitationSchedule::query()
        //     ->published()
        //     ->whereDate('visitDate', $request->visitDate)
        //     ->where('visitTime', $request->visitTime)
        //     ->count();

        // if ($bookedCount >= 9) {
        //     return response()->json([
        //         'success' => false,
        //         'message' => 'Khung giờ này đã đủ 9 lượt đăng ký, vui lòng chọn khung giờ khác.'
        //     ], 422);
        // }

        try {
            $schedule = VisitationSchedule::create([
                'visitDate' => $request->visitDate,
                'visitTime' => $request->visitTime,
                'visitEndTime' => $request->visitEndTime,
                'pt' => $request->pt,
                'toPhamNhan' => $request->toPhamNhan,
                'visitGroup' => $visitGroup,
                'childVisitGroup' => $request->childVisitGroup,
                'identification' => $request->identification,
                'reason' => $request->reason,
                'count' => $request->count,
                'title' => $request->prisoner_name,
                'prisoner_id' => $prisoner->id,
                'prisoner_name' => $request->prisoner_name,
                'prisoner_sex' => $request->prisoner_sex,
                'prisoner_birthday' => $request->prisoner_birthday,
                'prisoner_address' => $request->prisoner_address,
                'relatives' => $request->relatives,
                'customer_id' => $request->user()->id,
            ]);

            $token = Str::uuid()->toString();
            $schedule->update([
                'qr_token' => $token
            ]);

            $qrCode = (string) QrCode::format('svg')
                    ->size(300)
                    ->generate($token);

            $scheduleResponse = collect($schedule->toArray())
                ->merge([
                    'prisoner_code' => $prisoner->prisoner_code,
                ]);

            return response()->json([
                'success' => true,
                'message' => 'Đăng ký lịch thăm thành công',
                'data' => $scheduleResponse,
                'qr_code' =>  'data:image/svg+xml;base64,' . base64_encode($qrCode)
            ], 201);

        } catch (\Exception $e) {

            \Log::error($e);

            return response()->json([
                'success' => false,
                'message' => 'Có lỗi xảy ra khi tạo lịch thăm'
            ], 500);
        }
    }

    public function verify($token)
    {
        $schedule = VisitationSchedule::query()
            ->with('prisoner')
            ->where('qr_token', $token)->first();

        if (!$schedule) {
            return response()->json([
                'success' => false,
                'message' => 'QR không hợp lệ'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $schedule
        ]);
    }

     public function list(Request $request)
    {
        $schedules = VisitationSchedule::query()
            ->with('prisoner')
            ->where('customer_id', $request->user()->id)
            ->latest()
            ->get();

        // Không trả danh sách SĐT/tên thân nhân khác của phạm nhân cho khách hàng.
        $schedules->each(fn ($s) => $s->prisoner?->makeHidden(['phones']));

        return response()->json($schedules);
    }

     public function nearest(Request $request)
    {
        $schedule = VisitationSchedule::query()
            ->published()
            ->with('prisoner')
            ->where('customer_id', $request->user()->id)
            ->whereDate('visitDate', '>=', Carbon::today())
            ->orderBy('visitDate', 'asc')
            ->get();

        $schedule->each(fn ($s) => $s->prisoner?->makeHidden(['phones']));

        if (!$schedule) {
            return response()->json([
                'success' => false,
                'message' => 'Không có lịch thăm sắp tới.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Lấy lịch thăm thành công.',
            'data' => $schedule,
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => ['required', 'string', \Illuminate\Validation\Rule::enum(\App\Enums\VisitationScheduleStatusEnum::class)],
        ]);

        $schedule = VisitationSchedule::findOrFail($id);

        $schedule->update([
            'status' => $request->status,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Cập nhật trạng thái thành công',
            'data' => $schedule,
        ]);
    }
}
