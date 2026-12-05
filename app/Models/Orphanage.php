<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Observers\OrphanageObserver;
use Carbon\Carbon;
use CyrildeWit\EloquentViewable\Contracts\Viewable;
use CyrildeWit\EloquentViewable\InteractsWithViews;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Searchable\Searchable as SpatieSearchable;
use Spatie\Searchable\SearchResult;
use Throwable;

#[ObservedBy(OrphanageObserver::class)]
class Orphanage extends Model implements HasMedia, SpatieSearchable, Viewable
{
    use HasFactory, InteractsWithMedia, InteractsWithViews;
    use \Laravel\Scout\Searchable {
        searchable as protected scoutSearchable;
        unsearchable as protected scoutUnsearchable;
    }

    protected $fillable = [
        'name',
        'data_identity',
        'status',
        'slug',
        'data',
        'data_identity_promoter',
        'data_address',
        'data_financial_infos',
        'data_stats',
        'data_education',
        'data_needs',
        'data_projects',
        'city_id',
        'responsable_id',
        'run_at',
        'location',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'datas' => 'array',
        'data_identity' => 'array',
        'data_identity_promoter' => 'array',
        'data_address' => 'array',
        'data_financial_infos' => 'array',
        'data_stats' => 'array',
        'data_education' => 'array',
        'data_needs' => 'array',
        'data_projects' => 'array',
        'location' => 'array',
    ];

    /**
     * Keys of data_needs with their public label.
     */
    public const NEEDS = [
        'food_needs' => 'Alimentaire',
        'health_needs' => 'Santé & hygiène',
        'school_needs' => 'Scolarité',
        'clothes_needs' => 'Vêtements',
        'ludic_needs' => 'Loisirs',
        'other_needs' => 'Autres',
    ];

    /**
     * Labels of the needs this orphanage has filled in, keyed by data_needs key.
     */
    public function filledNeeds(): array
    {
        return array_filter(
            self::NEEDS,
            fn ($key) => trim(strip_tags($this->data_needs[$key] ?? '')) !== '',
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Map coordinates, or null when unknown.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function coordinates(): ?array
    {
        $lat = $this->location['lat'] ?? null;
        $lng = $this->location['lng'] ?? null;

        return is_numeric($lat) && is_numeric($lng) ? ['lat' => (float) $lat, 'lng' => (float) $lng] : null;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('profile_images')->singleFile();
    }

    public function getSearchResult(): SearchResult
    {
        $url = route('public.orphanages.details', ['orphanage_slug' => $this->slug]);

        return new SearchResult(
            $this,
            $this->name,
            $url
        );
    }

    public function shouldBeSearchable(): bool
    {
        return (int) $this->status === 1;
    }

    public function searchableAs(): string
    {
        return 'orphanages';
    }

    /**
     * Synchronise l'index de recherche sans jamais faire échouer l'enregistrement en base
     * si Typesense est indisponible ou mal configuré (la recherche bascule sur MySQL).
     */
    public function searchable()
    {
        try {
            $this->scoutSearchable();
        } catch (Throwable $e) {
            Log::warning('Typesense index sync failed on save.', [
                'orphanage_id' => $this->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function unsearchable()
    {
        try {
            $this->scoutUnsearchable();
        } catch (Throwable $e) {
            Log::warning('Typesense index sync failed on delete.', [
                'orphanage_id' => $this->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function toSearchableArray(): array
    {
        if (config('scout.driver') === 'typesense') {
            // Curly apostrophes (’) are indexed as straight ones so they act as word separators
            $text = fn (?string $value) => str_replace('’', "'", trim(strip_tags((string) $value)));

            return [
                'id' => (string) $this->getKey(),
                'name' => $text($this->name),
                'localisation' => $text($this->data_address['localisation'] ?? ''),
                'city_name' => $text($this->city?->name),
                'status' => (int) $this->status,
                'created_at' => $this->created_at?->timestamp ?? time(),
            ];
        }

        return [
            'name' => $this->name ?? '',
            'data_address->localisation' => $this->data_address['localisation'] ?? '',
        ];
    }

    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [
                    'name' => 'id',
                    'type' => 'string',
                ],
                [
                    'name' => 'name',
                    'type' => 'string',
                ],
                [
                    'name' => 'localisation',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'city_name',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'status',
                    'type' => 'int32',
                ],
                [
                    'name' => 'created_at',
                    'type' => 'int64',
                ],
            ],
            'default_sorting_field' => 'created_at',
            // "Biyem-Assi" / "Saint-Joseph" / "l'église" are also found word by word
            'token_separators' => ['-', "'", '.', ','],
        ];
    }

    public function typesenseSearchParameters(): array
    {
        return [
            'query_by' => 'name,localisation,city_name',
            'prioritize_exact_match' => false,
            'num_typos' => 2,
        ];
    }

    public function tags()
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    public function city()
    {
        return $this->belongsTo(City::class);
    }

    public function dons()
    {
        return $this->hasMany(Donation::class);
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function donations(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    public function versements(): HasMany
    {
        return $this->hasMany(Versement::class);
    }

    /**
     * Dons reçus pour cet orphelinat depuis la remise à zéro, moins ce qui lui a déjà été versé
     * (ou est en cours de versement) sur ces fonds. Un versement partiel laisse donc le reste disponible,
     * et un versement financé par les fonds non attribués ne consomme pas les dons de l'orphelinat.
     */
    public function getAvailableDonationAmount(): float
    {
        $since = Versement::payoutResetDate();

        $donations = (float) $this->donations()
            ->where('payment_status', PaymentStatus::SUCCESS->value)
            ->where('created_at', '>', $since)
            ->sum('amount');

        $committed = (float) $this->versements()
            ->committed()
            ->fromOrphanageFunds()
            ->where('created_at', '>', $since)
            ->sum('amount');

        return max(0.0, $donations - $committed);
    }

    public function hasPendingVersement(): bool
    {
        return $this->versements()
            ->where('payment_status', PaymentStatus::PENDING->value)
            ->exists();
    }

    public function project_categories(): BelongsToMany
    {
        return $this->belongsToMany(ProjectCategory::class);
    }
}
