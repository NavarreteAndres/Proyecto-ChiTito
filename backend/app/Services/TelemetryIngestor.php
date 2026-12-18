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
            if ($data['version'] === 4) $values += $this->foodSensors($data);
            elseif ($data['version'] === 3) $values += $this->currentSensors($data);
            elseif ($data['version'] !== 2) throw new InvalidArgumentException('Unsupported telemetry version');
            else $values += $this->sensorValues($data);
        }
        DB::transaction(function() use($values,$data){
            $d=Device::where('identifier',config('chitito.device'))->lockForUpdate()->firstOrFail();
            $values['gramos_estimados']=$d->estimateFoodGrams($values['peso_raw'],$values['sensores']['estados']['gramos']??null);
            if (($data['version']??null)===4 && !$this->feed($d,$data,$values['gramos_estimados'])) return;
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

    public static function validUid(mixed $uid): bool
    {
        return is_string($uid) && preg_match('/^(?:[A-F0-9]{8}|[A-F0-9]{14}|[A-F0-9]{20})$/D',$uid)===1;
    }

    private function foodSensors(array $data): array
    {
        $states=$data['estados']??null;
        if (!is_array($states)) throw new InvalidArgumentException('Missing sensor state');
        foreach (['gramos'=>5000,'nivel_pct'=>100] as $key=>$max) {
            $value=$data[$key]??null;
            $state=$states[$key]??null;
            if (!in_array($state,['ok','pending','unavailable'],true) ||
                ($state==='ok' ? !$this->bounded($value,$max) : $value!==null))
                throw new InvalidArgumentException('Invalid food reading');
        }
        foreach (['session','sequence','motion_epoch'] as $key) {
            if (!is_int($data[$key]??null) || !$this->bounded($data[$key],4294967295))
                throw new InvalidArgumentException('Invalid sequence');
        }
        foreach (['estable','habilitado','rfid_ready','rfid_busy','rfid_crowded','servo_calibrated'] as $key) {
            if (!is_bool($data[$key]??null)) throw new InvalidArgumentException('Invalid device flag');
        }
        if (array_key_exists('food_ready',$data) && !is_bool($data['food_ready']))
            throw new InvalidArgumentException('Invalid serving readiness');
        if (array_key_exists('gate_position_supported',$data) && !is_bool($data['gate_position_supported']))
            throw new InvalidArgumentException('Invalid gate position flag');
        if (array_key_exists('timed_food_ready',$data) && !is_bool($data['timed_food_ready']))
            throw new InvalidArgumentException('Invalid timed serving readiness');
        $tags=$data['tags']??null;
        if (!is_array($tags) || !array_is_list($tags) || count($tags)>4 ||
            !in_array($data['modo']??null,['idle','food','closing_food','calibrating','error'],true) ||
            !$this->bounded($data['bajo_pct']??null,100) ||
            (isset($data['progreso']) && !$this->bounded($data['progreso'],100)) ||
            (isset($data['gate_angle']) && (!is_int($data['gate_angle']) || !$this->bounded($data['gate_angle'],180))))
            throw new InvalidArgumentException('Invalid RFID or servo state');
        foreach ($tags as $uid) if (!self::validUid($uid)) throw new InvalidArgumentException('Invalid RFID');
        return ['gramos'=>$data['gramos']??null,'sensores'=>[
            'estados'=>array_intersect_key($states,['gramos'=>true,'nivel_pct'=>true]),
        ]+array_intersect_key($data,array_flip(['session','estable','bajo_pct','modo','habilitado','progreso',
            'rfid_ready','rfid_busy','servo_calibrated','gate_angle','food_ready','gate_position_supported','timed_food_ready']))];
    }

    private function feed(Device $device, array $data, ?float $estimatedGrams): bool
    {
        $previous=$device->feeding_state??[];
        if (($previous['session']??null)===$data['session'] &&
            ($previous['sequence']??0)>=$data['sequence']) return false;
        $tags=array_values(array_unique($data['tags']));
        $pet=null;
        if (count($tags)===1 && !$data['rfid_crowded'] && $data['rfid_ready'] && !$data['rfid_busy']) {
            $pet=DB::table('pet_tags')->join('pets','pets.id','=','pet_tags.pet_id')
                ->where('pets.device_id',$device->id)->whereNull('pets.deleted_at')->where('uid',$tags[0])
                ->value('pets.id');
        }
        $identity=match(true) {
            !$data['rfid_ready'] || $data['rfid_busy'] => 'none',
            $data['rfid_crowded'] || count($tags)>1 => 'ambiguous',
            $pet!==null => 'known',
            count($tags)===1 => 'unknown',
            default => 'none',
        };
        $at=now();
        $weightReference=($data['estados']['gramos']??null)==='pending' ? $device->estimated_tare_raw : null;
        $weight=$weightReference!==null
            ? $estimatedGrams
            : ($data['estable'] && isset($data['gramos']) ? (float)$data['gramos'] : null);
        [$state,$entry,$identified]=app(FeedingTracker::class)->advance($previous,[
            'at'=>$at->timestamp, 'session'=>$data['session'], 'sequence'=>$data['sequence'],
            'epoch'=>$data['motion_epoch'], 'weight'=>$weight, 'weight_reference'=>$weightReference,
            'identity'=>$identity, 'pet'=>$pet===null?null:(int)$pet,
            'idle'=>$data['modo']==='idle' && !$data['rfid_busy'] && $data['session']>0,
        ],max(5,min(90,config('chitito.feeding_grace_seconds'))),
          max(1,min(100,config('chitito.feeding_min_grams'))));
        if ($identified!==null) DB::table('pet_identifications')->insert([
            'device_id'=>$device->id,'pet_id'=>$identified,'identified_at'=>$at]);
        if ($entry) {
            $entry['pet_name']=$entry['pet_id'] ? DB::table('pets')->where('id',$entry['pet_id'])->value('nombre') : null;
            $entry['weight_estimated']=$weightReference!==null;
            DB::table('feeding_sessions')->insert(['device_id'=>$device->id]+$entry);
        }
        $device->feeding_state=$state;
        return true;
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
        $uid=$data['uid']??null;
        if ($uid!==null && (!self::validUid($uid) || $state!=='done')) return false;
        $query=DB::table('operations')->where('device_id',$device->id)->where('id',$id)
            ->whereIn('state',$state==='running'?['sent','uncertain']:['sent','uncertain','running'])
            ;
        if ($uid!==null) $query->where('type','rfid_enroll')->where('created_at','>=',now()->subSeconds(150));
        elseif ($state==='done') $query->where('type','!=','rfid_enroll');
        return $query->update(['state'=>$state,'amount'=>$amount,'error'=>$error,'rfid_uid'=>$uid,'updated_at'=>now()])===1;
    }
}
