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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CommerceController extends Controller
{
    public function index(Request $request)
    {
        $section = $request->query('section', 'orders');
        abort_unless(in_array($section, ['orders', 'deposits', 'transactions', 'ledger', 'categories', 'products', 'lookup', 'trash']), 404);
        if ($section === 'lookup') {
            return $this->lookup($request);
        }
        $trash = $section === 'trash';
        if ($trash) {
            $section = $request->query('type') === 'deposits' ? 'deposits' : 'orders';
        }
        $query = match ($section) {
            'orders' => Order::with('items', 'payment'),
            'deposits' => DepositRequest::with('payment'),
            'transactions' => BankTransaction::with('payment'),
            'ledger' => PrisonerLedgerEntry::query(),
            'categories' => ProductCategory::withCount('products'),
            'products' => Product::with('productCategory'),
        };
        if (in_array($section, ['orders', 'deposits'])) {
            $trash ? $query->whereNotNull('trashed_at') : $query->whereNull('trashed_at');
        }
        if ($request->filled('status') && in_array($section, ['orders', 'deposits', 'transactions'])) {
            $query->where('status', $request->string('status')->toString());
        }

        return view('admin.commerce.index', [
            'section' => $section,
            'trash' => $trash,
            'records' => $query->latest()->paginate(30)->withQueryString(),
            'categories' => ProductCategory::orderBy('position')->orderBy('name')->get(),
        ]);
    }

    /** Tra cứu theo tên hoặc số giam: phạm nhân đã nhận tiền lưu ký / đơn hàng thế nào. */
    private function lookup(Request $request)
    {
        $keyword = trim((string) $request->query('q', ''));
        $prisoners = collect();
        $orders = $deposits = $ledgerTotals = collect();
        if (mb_strlen($keyword) >= 2) {
            $like = '%'.addcslashes($keyword, '%_\\').'%';
            $prisoners = Prisoner::query()
                ->where(fn ($query) => $query->where('prisoner_code', 'like', $like)
                    ->orWhereHas('translations', fn ($t) => $t->where('title', 'like', $like)))
                ->orderBy('prisoner_code')->limit(20)->get();
            $ids = $prisoners->pluck('id');
            $orders = Order::with('items', 'payment')->whereIn('prisoner_id', $ids)->latest()->get()->groupBy('prisoner_id');
            $deposits = DepositRequest::with('payment')->whereIn('prisoner_id', $ids)->latest()->get()->groupBy('prisoner_id');
            $ledgerTotals = PrisonerLedgerEntry::whereIn('prisoner_id', $ids)
                ->selectRaw('prisoner_id, SUM(amount) as total')->groupBy('prisoner_id')->pluck('total', 'prisoner_id');
        }

        return view('admin.commerce.lookup', compact('keyword', 'prisoners', 'orders', 'deposits', 'ledgerTotals'));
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
            $order->update($data);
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
            $deposit->update($data);
        });

        return back()->with('success', 'Đã cập nhật trạng thái lưu ký.');
    }

    /** Trạng thái đã xong, được phép chuyển vào thùng rác. */
    private const TRASHABLE = [
        'orders' => ['DELIVERED', 'CANCELLED'],
        'deposits' => ['COMPLETED', 'CANCELLED'],
    ];

    public function trash(string $type, int $id)
    {
        $record = $this->trashRecord($type, $id);
        if (! in_array($record->status, self::TRASHABLE[$type], true)) {
            throw ValidationException::withMessages(['status' => 'Chỉ chuyển vào thùng rác khi đã hoàn tất hoặc đã hủy.']);
        }
        $record->update(['trashed_at' => now()]);

        return back()->with('success', 'Đã chuyển #'.$record->id.' vào thùng rác.');
    }

    public function restore(string $type, int $id)
    {
        $this->trashRecord($type, $id)->update(['trashed_at' => null]);

        return back()->with('success', 'Đã khôi phục #'.$id.'.');
    }

    private function trashRecord(string $type, int $id): Order|DepositRequest
    {
        abort_unless(isset(self::TRASHABLE[$type]), 404);

        return ($type === 'orders' ? Order::query() : DepositRequest::query())->findOrFail($id);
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
