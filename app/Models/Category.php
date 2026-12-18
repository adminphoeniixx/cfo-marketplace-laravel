<?php

namespace App\Models;

use App\Services\BunnyCdn;
use App\Services\Emoji;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var list<string> */
    protected $appends = ['image_url'];

    /**
     * Renderable URL for the stored image — signed when the pull zone uses
     * token authentication, and passed through when it is already absolute.
     */
    public function getImageUrlAttribute(): ?string
    {
        return BunnyCdn::display($this->image_path);
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
        ];
    }

    /**
     * The tile's glyph: the admin's own if they set one, and something read
     * off the name if they did not.
     */
    public function glyph(): string
    {
        return Emoji::forCategory($this->icon, $this->name);
    }

    /**
     * Who the shopper calls or WhatsApps about this category, or null when
     * nobody is set. WhatsApp falls back to the calling number, since most
     * people give one number for both.
     *
     * @return array{phone: string, whatsapp: string, call_url: string, whatsapp_url: string}|null
     */
    public function contact(): ?array
    {
        $phone = $this->contact_phone;
        $whatsapp = $this->whatsapp_phone ?: $phone;

        if (! $phone && ! $whatsapp) {
            return null;
        }

        $phone ??= $whatsapp;

        return [
            'phone' => '+91'.$phone,
            'whatsapp' => '+91'.$whatsapp,
            'call_url' => 'tel:+91'.$phone,
            'whatsapp_url' => 'https://wa.me/91'.$whatsapp,
        ];
    }

    /** "+91 86790 08724", "08679008724" and "8679008724" are one number. */
    public static function normalisePhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';

        return $digits === '' ? null : substr($digits, -10);
    }

    protected static function booted(): void
    {
        static::creating(function (Category $category) {
            $category->slug ??= static::uniqueSlug($category->name);
        });
    }

    public static function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name);
        $slug = $base;
        $i = 2;

        while (static::where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('position');
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * @return BelongsToMany<Product, $this>
     */
    public function allProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class);
    }

    /**
     * @param  Builder<Category>  $query
     * @return Builder<Category>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
