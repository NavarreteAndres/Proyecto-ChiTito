<?php
namespace App\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PhpMqtt\Client\{MqttClient, ConnectionSettings};

class OperationController
{
    public function index()
    {
        $rows = DB::table('operations as operation')
            ->leftJoin('pet_tags as tag','tag.uid','=','operation.rfid_uid')
            ->where('operation.device_id',Device::current()->id)->latest('operation.id')->limit(20)
            ->get(['operation.id','operation.type','operation.state','operation.error','operation.amount',
                'operation.created_at','operation.rfid_uid','tag.id as linked_tag_id'])->map(function ($row) {
                $row->tag_detected = (bool)$row->rfid_uid;
                $row->tag_linked = $row->linked_tag_id !== null;
                unset($row->rfid_uid,$row->linked_tag_id);
                return $row;
            });
        return response()->json($rows)->header('Cache-Control', 'no-store');
    }

    private function servoRules(): array
    {
        return [
            'closed'=>'required|integer|between:0,180',
            'opened'=>'required|integer|between:0,180|different:closed',
            'travel'=>'required|integer|between:100,3000',
            'limit'=>'required|integer|gt:travel|max:30000',
            'maximum'=>'required|numeric|between:1,5000',
        ];
    }

    public function store(Request $request)
    {
        return $this->dispatchOperation($request,Device::current());
    }

    private function dispatchOperation(Request $request, Device $device)
    {
        $rules = [
            'tare'=>[], 'empty'=>[], 'full'=>[],
            'rfid_enroll'=>[],
            'gate_jog'=>['value'=>'required|integer|between:-5,5|not_in:0'],
            'gate_position'=>['value'=>'required|integer|in:30,90,150'],
            'stability'=>['value'=>'required|integer|between:1,100000'],
            'weight'=>['value'=>'required|numeric|between:1,5000'],
            'thresholds'=>['value'=>'required|numeric|between:0,100','low'=>'required|numeric|between:1,99'],
            'serve_food'=>['portion'=>'required|in:small,medium,full'],
            'serve_timed_food'=>[],
            'food_servo'=>$this->servoRules() + ['no_flow'=>'required|integer|between:500,30000',
                'tolerance'=>'required|numeric|between:0,5000','fine_at'=>'required|numeric|between:0,5000',
                'fine'=>'required|integer|between:-1,180'],
        ];
        $type = $request->validate(['type'=>'required|string','params'=>'present|array'])['type'];
        abort_unless(array_key_exists($type, $rules), 422, 'Operación desconocida.');
        $params = Validator::make($request->input('params'), $rules[$type])->validate();
        foreach ($params as $key=>&$value) {
            if ($key !== 'portion') $value = str_contains($rules[$type][$key], '|integer|') ? (int)$value : (float)$value;
        }
        unset($value);

        $c = config('chitito.mqtt');
        abort_unless(!empty($c['publisher']) && !empty($c['publisher_password']) && !empty($c['host']), 503, 'Publicador no configurado.');
        [$id, $session, $expires, $payload] = DB::transaction(function () use ($device,$type,$params) {
            $locked = Device::lockForUpdate()->findOrFail($device->id);
            $latest = $locked->measurements()->latest('received_at')->latest('id')->first();
            $session = $latest?->sensores['session'] ?? 0;
            abort_unless($locked->connectionState()==='online' && $session &&
                $latest->received_at->gt(now()->subSeconds(8)), 409, 'ESP32 sin sesión de control reciente.');
            $sensors=$latest->sensores;
            abort_unless(array_key_exists('rfid_ready',$sensors),409,'Actualiza primero el firmware del ESP32.');
            abort_unless(($sensors['modo']??null)==='idle',409,'El dispensador está ocupado.');
            $payload=$params;
            if ($type==='rfid_enroll') {
                abort_unless($sensors['rfid_ready'],409,'Lector RFID no disponible.');
                $payload=['seconds'=>max(5,min(120,config('chitito.rfid_enrollment_seconds')))];
            }
            if ($type==='serve_food') {
                $ready = $sensors['food_ready'] ?? $sensors['habilitado'] ?? false;
                abort_unless($ready && ($sensors['servo_calibrated']??false)
                    && ($sensors['estable']??false) && ($sensors['estados']['gramos']??null)==='ok',409,
                    'La compuerta y la báscula deben estar calibradas y habilitadas.');
                abort_if(!empty($locked->feeding_state['visit']),409,'Hay una visita al plato en curso.');
                $amount=$locked->food_portions[$params['portion']]??null;
                abort_unless(is_int($amount) && $amount>0,422,'Configura los gramos de esa porción.');
                $params['value']=$amount;
                $payload=['value'=>$amount];
            }
            if ($type==='serve_timed_food') {
                abort_unless(array_key_exists('timed_food_ready',$sensors),409,'Actualiza el firmware para servir con un solo botón.');
                abort_unless($sensors['timed_food_ready']===true,409,'Termina el ajuste de la compuerta antes de servir.');
                abort_if(!empty($locked->feeding_state['visit']),409,'Hay una visita al plato en curso.');
            }
            if ($type==='gate_jog' || $type==='gate_position') {
                if ($type==='gate_position')
                    abort_unless(($sensors['gate_position_supported']??false)===true,409,'Actualiza el firmware para usar las posiciones de prueba.');
                abort_unless(($sensors['habilitado']??false) && isset($sensors['gate_angle']),409,
                    'Activa la prueba local e indica un ángulo inicial antes de mover la compuerta.');
                abort_if(!empty($locked->feeding_state['visit']),409,'Hay una visita al plato en curso.');
            }
            if ($type==='food_servo') abort_if($sensors['habilitado']??false,409,'Deshabilita el servo antes de guardar.');
            $waiting = DB::table('operations')->where('device_id',$device->id)
                ->whereIn('state',['sent','running','uncertain'])->where('created_at','>',now()->subSeconds(45))->exists()
                || ($sensors['rfid_busy']??false);
            abort_if($waiting,409,'Hay una operación pendiente de confirmación.');
            $expires = now()->addSeconds(15);
            $id = DB::table('operations')->insertGetId(['device_id'=>$device->id,'type'=>$type,
                'params'=>json_encode($type==='rfid_enroll'?$payload:$params,JSON_THROW_ON_ERROR),'state'=>'sent','expires_at'=>$expires,
                'created_at'=>now(),'updated_at'=>now()]);
            return [$id,$session,$expires->timestamp,$payload];
        });
        try {
            $client = new MqttClient($c['host'],$c['port'],'chitito-ui-'.bin2hex(random_bytes(6)));
            $settings = (new ConnectionSettings())->setUsername($c['publisher'])->setPassword($c['publisher_password'])
                ->setUseTls(true)->setTlsVerifyPeer(true)->setTlsVerifyPeerName(true)->setTlsSelfSignedAllowed(false)
                ->setTlsCertificateAuthorityFile($c['ca'])->setConnectTimeout(3)->setSocketTimeout(3);
            $client->connect($settings,true);
            $client->publish('chitito/'.$device->identifier.'/command',
                json_encode(['protocol'=>4,'id'=>$id,'session'=>$session,'expires'=>$expires,'type'=>$type,'params'=>(object)$payload],JSON_THROW_ON_ERROR),0,false);
            $client->disconnect();
        } catch (\Throwable) {
            DB::table('operations')->where('id',$id)->where('state','sent')->update(['state'=>'uncertain','error'=>'delivery_uncertain','updated_at'=>now()]);
        }
        return response()->json(['id'=>$id],202)->header('Cache-Control','no-store');
    }
}
