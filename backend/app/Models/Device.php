<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Device extends Model
{
    private const COUNTS_PER_ESTIMATED_GRAM = 1000;

    protected $guarded=[];
    protected $hidden=['feeding_state','food_portions','estimated_tare_raw'];
    protected function casts(): array { return ['feeding_state'=>'array','food_portions'=>'array','estimated_tare_raw'=>'integer','identificada_at'=>'datetime','last_seen_at'=>'datetime','status_received_at'=>'datetime']; }
    public function measurements() { return $this->hasMany(Measurement::class); }
    public static function current(): self {
        return self::where('identifier',config('chitito.device'))->firstOrFail();
    }
    public function estimateFoodGrams(?int $raw, ?string $weightStatus): ?float {
        if ($weightStatus!=='pending' || $raw===null || $this->estimated_tare_raw===null) return null;
        $grams=round(abs($raw-$this->estimated_tare_raw)/self::COUNTS_PER_ESTIMATED_GRAM,1);
        return $grams<=5000 ? $grams : null;
    }
    public function connectionState(): string {
        if ($this->broker_status === 'offline') return 'offline';
        if (!$this->last_seen_at) return 'unknown';
        return $this->last_seen_at->lt(now()->subSeconds(config('chitito.stale_seconds'))) ? 'stale' : 'online';
    }
}
