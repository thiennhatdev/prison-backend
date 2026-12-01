<?php

namespace App\Models;

use A17\Twill\Models\Behaviors\HasBlocks;
use A17\Twill\Models\Behaviors\HasTranslation;
use A17\Twill\Models\Behaviors\HasSlug;
use A17\Twill\Models\Behaviors\HasMedias;
use A17\Twill\Models\Behaviors\HasFiles;
use A17\Twill\Models\Behaviors\HasRevisions;
use A17\Twill\Models\Behaviors\HasPosition;
use A17\Twill\Models\Behaviors\Sortable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use A17\Twill\Models\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Enums\ToPhamNhanEnum;

class Prisoner extends Model implements Sortable
{
    use HasBlocks, HasTranslation, HasSlug, HasMedias, HasFiles, HasRevisions, HasPosition, HasFactory;

    protected $fillable = [
        'published',
        'title',
        'description',
        'position',
        'prisoner_code',
        'username',
        'is_allow_visit',
        'prisoner_birthday',
        'prisoner_sex',
        'prisoner_address',
        'phones',
        'to',
    ];
    
    public $translatedAttributes = [
        'title',
        'description',
    ];

     protected $casts = [
        'phones' => 'array',
        'to' => ToPhamNhanEnum::class,
    ];
    
    public $slugAttributes = [
        'title',
    ];

    public function getPrisonerSexLabelAttribute(): string
    {
        return [
            'MALE' => 'Nam',
            'FEMALE' => 'Nữ',
        ][$this->prisoner_sex] ?? '';
    }

     public function visitationSchedules(): HasMany
        {
        return $this->hasMany(VisitationSchedule::class, 'prisoner_id');
        }

    public function getToLabelAttribute(): string
    {
        return $this->to?->label() ?? '';
    }
    

    /**
     * Số điện thoại có nằm trong danh sách thân nhân của ít nhất 1 phạm nhân không.
     * Lọc sơ bộ bằng SQL theo 9 số cuối (không tải toàn bộ bảng vào RAM),
     * sau đó so khớp lại đúng như logic cũ trên tập nhỏ còn lại.
     */
    /** SĐT có nằm trong danh sách thân nhân của CHÍNH phạm nhân này không. */
    public function hasPhone(?string $phone): bool
    {
        $phone = preg_replace('/^84/', '0', (string) $phone);
        if ($phone === '') {
            return false;
        }

        return collect($this->phones ?? [])->pluck('phone')->filter(fn ($p) => (string) $p !== '')->contains($phone);
    }

    public static function hasRelativePhone(?string $phone): bool
    {
        $phone = preg_replace('/^84/', '0', (string) $phone);
        $digits = substr(preg_replace('/\D/', '', $phone), -9);
        if ($phone === '' || strlen($digits) < 9) {
            return false;
        }

        return static::query()
            ->where('phones', 'like', '%' . $digits . '%')
            ->select(['id', 'phones'])
            ->limit(200)
            ->get()
            ->contains(fn ($prisoner) => collect($prisoner->phones)->pluck('phone')->contains($phone));
    }
}
