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
        if ($topic === $base.'/result') return !$retained && $this->result($payload);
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
            if ($data['version'] === 3) $values += $this->currentSensors($data);
            elseif ($data['version'] !== 2) throw new InvalidArgumentException('Unsupported telemetry version');
            else $values += $this->sensorValues($data);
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

    private function currentSensors(array $data): array
    {
        $states=$data['estados']??null;
        if (!is_array($states)) throw new InvalidArgumentException('Missing sensor states');
        foreach (['gramos'=>5000,'nivel_pct'=>100,'ppm'=>1000] as $field=>$max) {
            $state=$states[$field]??null;
            $value=$data[$field]??null;
            if (!in_array($state,['ok','pending','unavailable'],true)
                || ($state==='ok' ? !$this->bounded($value,$max) : $value!==null)) {
                throw new InvalidArgumentException('Invalid sensor reading');
            }
        }
        $session=$data['session']??null;
        if (!is_int($session) || $session<0 || $session>4294967295
            || !is_bool($data['estable']??null) || !is_bool($data['habilitado']??null)
            || !$this->bounded($data['bajo_pct']??null,100)
            || (isset($data['progreso']) && !$this->bounded($data['progreso'],100))
            || !in_array($data['agua']??null,['unknown','low','enough'],true)
            || (isset($data['agua_prueba']) && !in_array($data['agua_prueba'],['none','wet','dry'],true))
            || (isset($data['tds_cambio']) && !in_array($data['tds_cambio'],['pending','unavailable','similar','changed','checking'],true))
            || !in_array($data['tds_estado']??null,['pending','normal','maintenance','unavailable'],true)
            || !in_array($data['modo']??null,['idle','food','water','pump','closing_water','closing_food','error'],true)) {
            throw new InvalidArgumentException('Invalid device state');
        }
        if (in_array($data['tds_estado'],['normal','maintenance'],true) && $states['ppm']!=='ok')
            throw new InvalidArgumentException('Invalid TDS state');
        return ['gramos'=>$data['gramos']??null,'ppm'=>$data['ppm']??null,
            'sensores'=>array_intersect_key($data,array_flip(['estados','agua','tds_estado','modo','habilitado','estable','session','bajo_pct','progreso','agua_prueba','tds_cambio']))];
    }

    private function bounded(mixed $value, int $max): bool
    {
        return (is_int($value) || is_float($value)) && $value>=0 && $value<=$max;
    }

    private function result(string $payload): bool
    {
        if (strlen($payload)>512) return false;
        $data=json_decode($payload,true);
        $id=$data['id']??null;
        $state=$data['state']??null;
        $amount=$data['amount']??null;
        $error=$data['error']??null;
        if (!is_int($id) || $id<1 || !in_array($state,['running','done','failed','rejected'],true)
            || ($amount!==null && !$this->bounded($amount,5000))
            || ($error!==null && (!is_string($error) || !preg_match('/^[a-z_]{1,64}$/D',$error)))) return false;
        $device=Device::where('identifier',config('chitito.device'))->firstOrFail();
        return DB::table('operations')->where('device_id',$device->id)->where('id',$id)
            ->whereIn('state',$state==='running'?['sent','uncertain']:['sent','uncertain','running'])
            ->update(['state'=>$state,'amount'=>$amount,'error'=>$error,'updated_at'=>now()])===1;
    }
}
