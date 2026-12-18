<?php
namespace App\Http\Controllers;
use App\Models\Device;
use App\Models\Measurement;
use App\Http\Requests\TelemetryRange;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
class TelemetryController
{
    private function latestSample(Device $device): ?Measurement {
        return $device->measurements()->orderByDesc('received_at')->orderByDesc('id')->first();
    }

    public function device() {
        $d=Device::current();
        $state=$d->connectionState();
        $latest=$this->latestSample($d);
        if ($latest && $state==='online') {
            $latest->gramos_estimados=$d->estimateFoodGrams($latest->peso_raw,$latest->sensores['estados']['gramos']??null);
        }
        return response()->json(['data'=>array_merge($d->toArray(),['connection_state'=>$state,'latest'=>$latest,'consumer'=>Cache::get('mqtt_health')])]);
    }

    public function zeroEstimatedWeight() {
        DB::transaction(function () {
            $device=Device::where('identifier',config('chitito.device'))->lockForUpdate()->firstOrFail();
            $latest=$this->latestSample($device);
            abort_unless($device->connectionState()==='online' && $latest?->peso_raw!==null &&
                $latest->received_at->gt(now()->subSeconds(config('chitito.stale_seconds'))) &&
                ($latest->sensores['modo']??null)==='idle' && ($latest->sensores['estados']['gramos']??null)==='pending',
                409,'Espera a que la báscula esté conectada y en reposo.');
            $device->estimated_tare_raw=$latest->peso_raw;
            $device->save();
        });
        return response()->noContent();
    }
    public function latest() { return response()->json(['data'=>$this->latestSample(Device::current())]); }
    public function history(TelemetryRange $r) {
        [$from,$to]=$r->bounds();
        return response()->json(Device::current()->measurements()->whereBetween('received_at',[$from,$to])->orderByDesc('received_at')->orderByDesc('id')->paginate($r->integer('per_page',25)));
    }
    public function chart(TelemetryRange $r) {
        [$from,$to]=$r->bounds();$d=Device::current();$bucket=max(1,(int)ceil($from->diffInSeconds($to)/240));
        // One cache entry per device; moving windows never accumulate cache rows.
        $key='chart:v3:'.$d->id;
        $signature=intdiv($from->timestamp,15).':'.intdiv($to->timestamp,15).':'.$bucket;
        $cached=Cache::get($key);
        if(($cached['signature']??null)===$signature) $data=$cached['data'];
        else {
        $data=$d->measurements()->whereBetween('received_at',[$from,$to])
            ->selectRaw('FLOOR(UNIX_TIMESTAMP(received_at) / ?) AS bucket, MIN(received_at) AS received_at, AVG(peso_raw) AS peso_raw, AVG(distancia_mm) AS distancia_mm, AVG(CASE WHEN sensores IS NOT NULL THEN nivel_pct END) AS nivel_calibrado, AVG(gramos) AS gramos, AVG(gramos_estimados) AS gramos_estimados, AVG(ppm) AS ppm, AVG(agua_pct) AS agua_pct, AVG(nivel_pct) AS nivel_pct, COUNT(*) AS samples',[$bucket])
            ->groupBy('bucket')->orderBy('bucket')->get()->map(fn($m)=>['received_at'=>$m->received_at->toISOString(),'peso_raw'=>$m->peso_raw === null ? null : (float)$m->getRawOriginal('peso_raw'),'distancia_mm'=>$m->distancia_mm === null ? null : (float)$m->getRawOriginal('distancia_mm'),'nivel_pct'=>$m->nivel_pct === null ? null : (float)$m->getRawOriginal('nivel_pct'),'nivel_calibrado'=>$m->nivel_calibrado === null ? null : (float)$m->nivel_calibrado,'gramos'=>$m->gramos,'gramos_estimados'=>$m->getRawOriginal('gramos_estimados') === null ? null : (float)$m->getRawOriginal('gramos_estimados'),'ppm'=>$m->ppm,'agua_pct'=>$m->getRawOriginal('agua_pct') === null ? null : (float)$m->getRawOriginal('agua_pct'),'samples'=>(int)$m->samples])->all();
        Cache::put($key,['signature'=>$signature,'data'=>$data],15);
        }
        return response()->json(['data'=>$data,'meta'=>['bucket_seconds'=>$bucket,'aggregation'=>'mean','timezone'=>'UTC']]);
    }
}
