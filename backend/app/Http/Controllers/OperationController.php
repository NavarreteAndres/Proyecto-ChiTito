<?php
namespace App\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PhpMqtt\Client\{MqttClient, ConnectionSettings};

class OperationController
{
    private function authorizeOperator(Request $request): Device
    {
        $hash = config('chitito.operator_hash');
        abort_unless(is_string($hash) && strlen($hash) === 64 && $request->bearerToken()
            && hash_equals($hash, hash('sha256', $request->bearerToken())), 403);
        return Device::where('identifier', config('chitito.device'))->firstOrFail();
    }

    public function index(Request $request)
    {
        $device = $this->authorizeOperator($request);
        $rows = DB::table('operations')->where('device_id', $device->id)->latest('id')->limit(20)->get();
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

    private const CALIBRATIONS = ['tare','weight','empty','full','tds','tds_limits','stability','water_dry','water_wet','water_reference'];

    private function fullCalibrationOpen(): bool
    {
        return now()->timestamp < (int)config('chitito.calibration_until');
    }

    public function calibration()
    {
        $rows = DB::table('operations')
            ->join('devices','devices.id','=','operations.device_id')
            ->where('devices.identifier', config('chitito.device'))
            ->whereIn('operations.type',self::CALIBRATIONS)->latest('operations.id')->limit(12)
            ->get(['operations.id','operations.type','operations.state','operations.error',
                'operations.created_at','operations.expires_at']);
        return response()->json(['open'=>$this->fullCalibrationOpen(),'history'=>$rows])
            ->header('Cache-Control','no-store');
    }

    public function calibrate(Request $request)
    {
        $type = $request->input('type');
        abort_unless(in_array($type,self::CALIBRATIONS,true),403);
        abort_unless($type==='tare' || $this->fullCalibrationOpen(),403,'El panel de calibración está cerrado.');
        $device = Device::where('identifier', config('chitito.device'))->firstOrFail();
        return $this->dispatchOperation($request,$device,true);
    }

    public function store(Request $request)
    {
        return $this->dispatchOperation($request,$this->authorizeOperator($request));
    }

    private function dispatchOperation(Request $request, Device $device, bool $publicCalibration = false)
    {
        $rules = [
            'tare'=>[], 'empty'=>[], 'full'=>[],
            'water_dry'=>[], 'water_wet'=>[], 'water_reference'=>[],
            'stability'=>['value'=>'required|integer|between:1,100000'],
            'weight'=>['value'=>'required|numeric|between:1,5000'],
            'thresholds'=>['value'=>'required|numeric|between:0,100','low'=>'required|numeric|between:1,99'],
            'tds'=>['value'=>'required|numeric|between:1,1000'],
            'tds_limits'=>['value'=>'required|numeric|between:0,999','high'=>'required|numeric|gt:value|max:1000'],
            'water_volume'=>['value'=>'required|numeric|between:1,5000'],
            'serve_food'=>['value'=>'required|numeric|between:1,5000'],
            'serve_water'=>['value'=>'required|numeric|between:1,5000'],
            'food_servo'=>$this->servoRules() + ['no_flow'=>'required|integer|between:500,30000',
                'tolerance'=>'required|numeric|between:0,5000','fine_at'=>'required|numeric|between:0,5000',
                'fine'=>'required|integer|between:-1,180'],
            'water_servo'=>$this->servoRules(),
            'pump'=>['enabled'=>'required|boolean','on'=>'required|integer|min:1|lte:max',
                'wait'=>'required|integer|between:1000,86400000','max'=>'required|integer|between:1,60000'],
        ];
        $type = $request->validate(['type'=>'required|string','params'=>'present|array'])['type'];
        abort_unless(array_key_exists($type, $rules), 422, 'OperaciÃ³n desconocida.');
        $params = Validator::make($request->input('params'), $rules[$type])->validate();
        foreach ($params as $key=>&$value) {
            $value = $key === 'enabled' ? (bool)$value : (str_contains($rules[$type][$key], '|integer|') ? (int)$value : (float)$value);
        }
        unset($value);

        $c = config('chitito.mqtt');
        abort_unless(!empty($c['publisher']) && !empty($c['publisher_password']) && !empty($c['host']), 503, 'Publicador no configurado.');
        [$id, $session, $expires] = DB::transaction(function () use ($device,$type,$params,$publicCalibration) {
            $locked = Device::lockForUpdate()->findOrFail($device->id);
            $latest = $locked->measurements()->latest('received_at')->latest('id')->first();
            $session = $latest?->sensores['session'] ?? 0;
            abort_unless($locked->connectionState()==='online' && $session &&
                $latest->received_at->gt(now()->subSeconds(8)), 409, 'ESP32 sin sesiÃ³n de control reciente.');
            if ($publicCalibration) {
                abort_unless(($latest->sensores['habilitado']??null)===false &&
                    ($latest->sensores['modo']??null)==='idle',409,
                    'La calibración requiere que los actuadores estén deshabilitados.');
                abort_if(DB::table('operations')->where('device_id',$device->id)
                    ->whereIn('type',self::CALIBRATIONS)->where('created_at','>',now()->subSeconds(4))
                    ->exists(),429,'Espera unos segundos entre ajustes.');
            }
            if (in_array($type,['water_dry','water_wet','water_reference'],true)) {
                abort_unless(isset($latest->sensores['agua_prueba']),409,
                    'El ESP32 todavía necesita la actualización de agua.');
            }
            $waiting = DB::table('operations')->where('device_id',$device->id)
                ->whereIn('state',['sent','running','uncertain'])->where('created_at','>',now()->subSeconds(45))->exists();
            abort_if($waiting,409,'Hay una operaciÃ³n pendiente de confirmaciÃ³n.');
            $expires = now()->addSeconds(15);
            $id = DB::table('operations')->insertGetId(['device_id'=>$device->id,'type'=>$type,
                'params'=>json_encode($params,JSON_THROW_ON_ERROR),'state'=>'sent','expires_at'=>$expires,
                'created_at'=>now(),'updated_at'=>now()]);
            return [$id,$session,$expires->timestamp];
        });
        try {
            $client = new MqttClient($c['host'],$c['port'],'chitito-ui-'.bin2hex(random_bytes(6)));
            $settings = (new ConnectionSettings())->setUsername($c['publisher'])->setPassword($c['publisher_password'])
                ->setUseTls(true)->setTlsVerifyPeer(true)->setTlsVerifyPeerName(true)->setTlsSelfSignedAllowed(false)
                ->setTlsCertificateAuthorityFile($c['ca'])->setConnectTimeout(3)->setSocketTimeout(3);
            $client->connect($settings,true);
            $client->publish('chitito/'.$device->identifier.'/command',
                json_encode(['id'=>$id,'session'=>$session,'expires'=>$expires,'type'=>$type,'params'=>(object)$params],JSON_THROW_ON_ERROR),0,false);
            $client->disconnect();
        } catch (\Throwable) {
            DB::table('operations')->where('id',$id)->where('state','sent')->update(['state'=>'uncertain','error'=>'delivery_uncertain','updated_at'=>now()]);
        }
        return response()->json(['id'=>$id],202)->header('Cache-Control','no-store');
    }
}
