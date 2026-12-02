<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BankTransaction;
use App\Models\DepositRequest;
use App\Models\Order;
use App\Models\Prisoner;
use App\Models\PrisonerLedgerEntry;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\CommerceService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CommerceController extends Controller
{
    /** Thứ tự tab trong trang Đơn hàng và lưu ký. */
    public const SECTIONS = [
        'orders' => 'Đơn hàng',
        'deposits' => 'Tiền lưu ký',
        'lookup' => 'Tra cứu đơn hàng / tiền lưu ký',
        'categories' => 'Danh mục mặt hàng',
        'products' => 'Mặt hàng',
        'transactions' => 'Giao dịch ngân hàng',
        'trash' => 'Thùng rác',
    ];

    private const RECEIVED_STATUSES = ['PAID', 'CREDITED', 'PAYMENT_RECEIVED', 'PREPARING', 'DELIVERED', 'COMPLETED'];

    public function index(Request $request)
    {
        $section = $request->query('section', 'orders');
        if ($section === 'ledger') {
            // Trang Sổ lưu ký cũ đã gộp vào trang Tra cứu.
            return redirect()->route('admin.commerce.index', ['section' => 'lookup']);
        }
        abort_unless(array_key_exists($section, self::SECTIONS), 404);
        if ($section === 'lookup') {
            return $this->lookup($request);
        }
        $trash = $section === 'trash';
        if ($trash) {
            $section = in_array($request->query('type'), ['deposits', 'transactions'], true) ? $request->query('type') : 'orders';
        }
        $query = match ($section) {
            'orders' => Order::with('items', 'payment'),
            'deposits' => DepositRequest::with('payment'),
            'transactions' => BankTransaction::with('payment'),
            'categories' => ProductCategory::withCount('products'),
            'products' => Product::with('productCategory'),
        };
        if (in_array($section, ['orders', 'deposits', 'transactions'])) {
            $trash ? $query->whereNotNull('trashed_at') : $query->whereNull('trashed_at');
        }
        if ($request->filled('status') && in_array($section, ['orders', 'deposits', 'transactions'])) {
            $query->where('status', $request->string('status')->toString());
        }

        return view('admin.commerce.index', [
            'sections' => self::SECTIONS,
            'section' => $section,
            'trash' => $trash,
            'records' => $query->latest()->paginate(30)->withQueryString(),
            'categories' => ProductCategory::orderBy('position')->orderBy('name')->get(),
        ]);
    }

    /** Tra cứu đơn hàng / tiền lưu ký theo tên, số giam và/hoặc khoảng ngày tạo (giờ Việt Nam). */
    private function lookup(Request $request)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $keyword = trim((string) ($filters['q'] ?? ''));
        $tz = 'Asia/Ho_Chi_Minh';
        $from = ! empty($filters['from']) ? Carbon::createFromFormat('Y-m-d', $filters['from'], $tz)->startOfDay()->utc() : null;
        $to = ! empty($filters['to']) ? Carbon::createFromFormat('Y-m-d', $filters['to'], $tz)->endOfDay()->utc() : null;
        if ($from && $to && $from->gt($to)) {
            throw ValidationException::withMessages(['to' => '“Đến ngày” phải bằng hoặc sau “Từ ngày”.']);
        }
        if ($keyword !== '' && mb_strlen($keyword) < 2) {
            throw ValidationException::withMessages(['q' => 'Nhập ít nhất 2 ký tự tên hoặc số giam.']);
        }
        $hasKeyword = $keyword !== '';
        $searched = $hasKeyword || $from || $to;
        $inRange = function ($query) use ($from, $to) {
            if ($from) {
                $query->where('created_at', '>=', $from);
            }
            if ($to) {
                $query->where('created_at', '<=', $to);
            }
        };

        $prisoners = null;
        $orders = $deposits = $ledger = collect();
        $totals = null;
        if ($searched) {
            $like = '%'.addcslashes($keyword, '%_\\').'%';
            $prisonerQuery = Prisoner::query()
                ->when($hasKeyword, fn ($query) => $query->where(fn ($query) => $query->where('prisoner_code', 'like', $like)
                    ->orWhereHas('translations', fn ($t) => $t->where('title', 'like', $like))))
                // Chỉ lọc theo ngày: lấy các phạm nhân có đơn hàng / lưu ký tạo trong khoảng đó.
                ->when(! $hasKeyword, fn ($query) => $query->where(fn ($query) => $query
                    ->whereIn('id', Order::query()->where($inRange)->select('prisoner_id'))
                    ->orWhereIn('id', DepositRequest::query()->where($inRange)->select('prisoner_id'))));
            $scope = function ($query) use ($inRange, $hasKeyword, $prisonerQuery) {
                $query->where($inRange)->when($hasKeyword, fn ($q) => $q->whereIn('prisoner_id', (clone $prisonerQuery)->select('id')));
            };
            $totals = [
                'deposit_received' => DepositRequest::where($scope)->whereIn('status', self::RECEIVED_STATUSES)->sum('amount'),
                'deposit_received_count' => DepositRequest::where($scope)->whereIn('status', self::RECEIVED_STATUSES)->count(),
                'deposit_completed' => DepositRequest::where($scope)->where('status', 'COMPLETED')->sum('amount'),
                'deposit_processing' => DepositRequest::where($scope)->whereIn('status', ['CREDITED', 'PAYMENT_RECEIVED', 'PREPARING'])->count(),
                'order_paid' => Order::where($scope)->whereIn('status', self::RECEIVED_STATUSES)->sum('total'),
                'order_paid_count' => Order::where($scope)->whereIn('status', self::RECEIVED_STATUSES)->count(),
                'order_delivered_count' => Order::where($scope)->where('status', 'DELIVERED')->count(),
            ];

            $prisoners = $prisonerQuery->orderBy('prisoner_code')->paginate(20)->withQueryString();
            $ids = $prisoners->getCollection()->pluck('id');
            $orders = Order::with('items', 'payment')->whereIn('prisoner_id', $ids)->where($inRange)->latest()->get()->groupBy('prisoner_id');
            $depositList = DepositRequest::with('payment')->whereIn('prisoner_id', $ids)->where($inRange)->latest()->get();
            $ledger = PrisonerLedgerEntry::whereIn('deposit_request_id', $depositList->pluck('id'))->get()->keyBy('deposit_request_id');
            $deposits = $depositList->groupBy('prisoner_id');
        }

        return view('admin.commerce.lookup', [
            'sections' => self::SECTIONS,
            'keyword' => $keyword,
            'from' => $filters['from'] ?? '',
            'to' => $filters['to'] ?? '',
            'searched' => $searched,
            'prisoners' => $prisoners,
            'orders' => $orders,
            'deposits' => $deposits,
            'ledger' => $ledger,
            'totals' => $totals,
            'received' => self::RECEIVED_STATUSES,
        ]);
    }

    public function category(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer|exists:product_categories,id',
            'name' => ['required', 'string', 'max:100', Rule::unique('product_categories', 'name')->ignore($request->input('id'))],
            'position' => 'required|integer|min:0|max:100000',
            'is_active' => 'required|boolean',
        ]);
        $category = isset($data['id']) ? ProductCategory::findOrFail($data['id']) : new ProductCategory;
        unset($data['id']);
        $category->fill($data)->save();

        return back()->with('success', 'Đã lưu danh mục mặt hàng.');
    }

    public function product(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer|exists:products,id', 'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000', 'price' => 'required|integer|min:1|max:100000000',
            'category_id' => 'required|integer|exists:product_categories,id',
            'image' => 'nullable|image|mimes:jpeg,png,webp|max:5120',
            'is_active' => 'required|boolean',
        ]);
        $product = isset($data['id']) ? Product::findOrFail($data['id']) : new Product;
        unset($data['id']);
        $image = $data['image'] ?? null;
        unset($data['image']);
        $oldPath = $product->image_path;
        $newPath = null;

        if ($image) {
            $newPath = $image->store('products', 'public');
            if (! $newPath) {
                throw ValidationException::withMessages(['image' => 'Không thể tải ảnh lên. Vui lòng thử lại.']);
            }
            $data['image_path'] = $newPath;
            $data['image_url'] = null;
        }

        try {
            $product->fill($data)->save();
        } catch (\Throwable $exception) {
            if ($newPath) {
                Storage::disk('public')->delete($newPath);
            }
            throw $exception;
        }
        if ($newPath && $oldPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return back()->with('success', 'Đã lưu mặt hàng.');
    }

    public function order(Request $request, int $id)
    {
        $data = $request->validate(['status' => 'required|in:PREPARING,DELIVERED']);
        DB::transaction(function () use ($id, $data) {
            $order = Order::whereKey($id)->lockForUpdate()->firstOrFail();
            $allowedFrom = $data['status'] === 'PREPARING'
                ? ['PAYMENT_RECEIVED', 'PAID']
                : ['PAYMENT_RECEIVED', 'PAID', 'PREPARING'];
            if (! in_array($order->status, $allowedFrom, true) || $order->payment?->status !== 'PAID') {
                throw ValidationException::withMessages(['status' => 'Đơn chưa nhận tiền hoặc trạng thái không hợp lệ.']);
            }
            $order->update($data + [$data['status'] === 'PREPARING' ? 'preparing_at' : 'delivered_at' => now()]);
        });

        return back()->with('success', 'Đã cập nhật đơn hàng.');
    }

    public function deposit(Request $request, int $id)
    {
        $data = $request->validate(['status' => 'required|in:PREPARING,COMPLETED']);
        DB::transaction(function () use ($id, $data) {
            $deposit = DepositRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            // CREDITED: trạng thái cũ trước khi tách bước, coi như "đã nhận tiền".
            $allowedFrom = $data['status'] === 'PREPARING'
                ? ['PAYMENT_RECEIVED', 'CREDITED']
                : ['PAYMENT_RECEIVED', 'CREDITED', 'PREPARING'];
            if (! in_array($deposit->status, $allowedFrom, true) || $deposit->payment?->status !== 'PAID') {
                throw ValidationException::withMessages(['status' => 'Yêu cầu lưu ký chưa nhận tiền hoặc trạng thái không hợp lệ.']);
            }
            $deposit->update($data + [$data['status'] === 'PREPARING' ? 'preparing_at' : 'completed_at' => now()]);
        });

        return back()->with('success', 'Đã cập nhật trạng thái lưu ký.');
    }

    public function trash(string $type, int $id)
    {
        $record = $this->trashRecord($type, $id);
        $record->update(['trashed_at' => now()]);

        return back()->with('success', 'Đã chuyển #'.$record->id.' vào thùng rác.');
    }

    public function restore(string $type, int $id)
    {
        $this->trashRecord($type, $id)->update(['trashed_at' => null]);

        return back()->with('success', 'Đã khôi phục #'.$id.'.');
    }

    private function trashRecord(string $type, int $id): Order|DepositRequest|BankTransaction
    {
        $query = match ($type) {
            'orders' => Order::query(),
            'deposits' => DepositRequest::query(),
            'transactions' => BankTransaction::query(),
            default => abort(404),
        };

        return $query->findOrFail($id);
    }

    public function reconcileTransaction(Request $request, int $id, CommerceService $service)
    {
        $data = $request->validate([
            'order_id' => 'required_without:payment_code|prohibits:payment_code|integer|min:1',
            'payment_code' => ['required_without:order_id', 'prohibits:order_id', 'string', 'regex:/^DH[A-Z0-9]{6,20}$/i'],
            'note' => 'required|string|min:10|max:500',
            'confirmed' => 'accepted',
        ]);
        $service->reconcileOrder($id, $data['payment_code'] ?? $data['order_id'], $request->user('twill_users')->id, $data['note']);

        return back()->with('success', 'Đã ghép giao dịch với đơn hàng và ghi nhận thanh toán.');
    }

    public function approveExpiredTransaction(Request $request, int $id, CommerceService $service)
    {
        $data = $request->validate([
            'note' => 'required|string|min:10|max:500',
            'confirmed' => 'accepted',
        ]);
        $payment = $service->approveExpiredTransaction($id, $request->user('twill_users')->id, $data['note']);

        return back()->with('success', $payment->order_id
            ? 'Đã duyệt giao dịch quá hạn và xác nhận đơn hàng.'
            : 'Đã duyệt giao dịch quá hạn và cộng tiền lưu ký cho phạm nhân.');
    }
}
