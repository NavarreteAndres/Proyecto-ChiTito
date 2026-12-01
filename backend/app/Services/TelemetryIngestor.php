<?php
namespace App\Services;
use App\Models\Device;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
class TelemetryIngestor
{
    public function ingest(string $topic,string $payload,bool $retained): bool {
        $base='chitito/'.config('chitito.device');
        if($topic===$base.'/status') {
            if(!in_array($payload,['online','offline'],true)) throw new InvalidArgumentException('Invalid status');
            $d=Device::where('identifier',config('chitito.device'))->firstOrFail();
            $d->broker_status=$payload;$d->status_received_at=now();
            // Retained status has no source timestamp: never refresh last_seen_at.
            if(!$retained && $payload==='online') $d->last_seen_at=now();
            $d->save();return false;
        }
        if($topic!==$base.'/telemetry') throw new InvalidArgumentException('Unexpected topic');
        if($retained) return false;
        if(strlen($payload)>2048) throw new InvalidArgumentException('Payload too large');
        try {$data=json_decode($payload,true,8,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new InvalidArgumentException('Invalid JSON');}
        if(!is_array($data) || ($data['device']??null)!==config('chitito.device')) throw new InvalidArgumentException('Wrong device');
        $limits=['peso_raw'=>[-2147483648,2147483647],'distancia_mm'=>[0,65535],'nivel_pct'=>[0,100]];$values=[];
        foreach($limits as $field=>[$min,$max]) {
            if(!array_key_exists($field,$data)) throw new InvalidArgumentException('Missing field');
            $v=$data[$field];
            if($v!==null && (!is_int($v) || $v<$min || $v>$max)) throw new InvalidArgumentException('Invalid sensor value');
            $values[$field]=$v;
        }
        if (array_key_exists('version',$data)) {
            if ($data['version'] !== 2) throw new InvalidArgumentException('Unsupported telemetry version');
            $values += $this->sensorValues($data);
        }
        DB::transaction(function() use($values){
            $d=Device::where('identifier',config('chitito.device'))->lockForUpdate()->firstOrFail();
            $d->measurements()->create($values+['received_at'=>now()]);
            $estado = ['last_seen_at'=>now(),'broker_status'=>'online'];
            if (isset($values['sensores']['mascota'])) {
                $estado += ['mascota'=>$values['sensores']['mascota'],'identificada_at'=>now()];
            }
            $d->update($estado);
        });
        return true;
    }

    private function sensorValues(array $data): array
    {
        $states = $data['estados'] ?? null;
        if (!is_array($states)) throw new InvalidArgumentException('Missing sensor states');
        $rules = [
            'gramos'=>fn($v)=>is_numeric($v) && !is_string($v) && $v >= 0 && $v <= 5000,
            'nivel_pct'=>fn($v)=>is_int($v) && $v >= 0 && $v <= 100,
            'agua_pct'=>fn($v)=>is_int($v) && $v >= 0 && $v <= 100,
            'ppm'=>fn($v)=>is_numeric($v) && !is_string($v) && $v >= 0 && $v <= 1000,
            'claridad'=>fn($v)=>in_array($v,['clear','slight','cloudy'],true),
        ];
        foreach ($rules as $field=>$valid) {
            $state = $states[$field] ?? null;
            if (!array_key_exists($field,$data) || !in_array($state,['ok','pending','unavailable'],true)
                || ($state === 'ok' ? !$valid($data[$field]) : $data[$field] !== null))
                throw new InvalidArgumentException('Invalid sensor field');
        }
        $step = $data['agua_tramo'] ?? null;
        if ($states['agua_pct'] === 'ok' ? !in_array($step,[0,1,2,3],true) || (($step===0)!==($data['agua_pct']===0)) : $step !== null)
            throw new InvalidArgumentException('Invalid water level');
        $low = $data['bajo_pct'] ?? null;
        if ($states['nivel_pct']==='ok' && (!is_numeric($low) || is_string($low) || $low<=0 || $low>=100))
            throw new InvalidArgumentException('Invalid food threshold');
        $lector = $data['lector'] ?? null;
        if ($lector !== null && !in_array($lector,['ok','unavailable','pending'],true)) throw new InvalidArgumentException('Invalid reader state');
        $pet = $data['mascota'] ?? null;
        if ($pet !== null && !in_array($pet,['chiquin','tito'],true)) throw new InvalidArgumentException('Invalid pet');
        return ['gramos'=>$data['gramos'],'agua_pct'=>$data['agua_pct'],'ppm'=>$data['ppm'],
            'sensores'=>['estados'=>array_intersect_key($states,$rules),'agua_tramo'=>$step,'bajo_pct'=>$states['nivel_pct']==='ok'?$low:null,
                         'lector'=>$lector,'claridad'=>$data['claridad'],'mascota'=>$pet]];
    }
}
