<?php
namespace App\Http\Controllers;

use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PetsController
{
    public function overview()
    {
        $device=Device::current();
        $id=$device->id;
        $identified=DB::table('pet_identifications')->join('pets','pets.id','=','pet_identifications.pet_id')
            ->where('pet_identifications.device_id',$id)->latest('pet_identifications.id')
            ->first(['pets.nombre','identified_at']);
        $latest=DB::table('feeding_sessions')->where('device_id',$id)->latest('id')
            ->first(['pet_name','consumed_grams','ended_at','identification']);
        $now=CarbonImmutable::now('UTC');
        $from=$now->subHours(24);
        $consumption=DB::table('pets')->leftJoin('feeding_sessions',function ($join) use ($from,$now) {
            $join->on('feeding_sessions.pet_id','=','pets.id')
                ->on('feeding_sessions.device_id','=','pets.device_id')
                ->where('feeding_sessions.identification','identified')
                ->whereBetween('feeding_sessions.ended_at',[$from,$now]);
        })->where('pets.device_id',$id)->whereNull('pets.deleted_at')
            ->select('pets.id','pets.nombre')
            ->selectRaw('COALESCE(SUM(feeding_sessions.consumed_grams), 0) as grams')
            ->groupBy('pets.id','pets.nombre')->orderBy('pets.nombre')->orderBy('pets.id')->get();
        $feedingPet=null;
        $feedingState=$device->feeding_state??[];
        $lastSeen=$feedingState['last_seen']??null;
        if (is_int($lastSeen) && $device->connectionState()==='online') {
            $age=$now->timestamp-$lastSeen;
            $pet=$consumption->firstWhere('id',$feedingState['last_pet']??null);
            if ($pet && $age>=0 && $age<10) {
                $feedingPet=['nombre'=>$pet->nombre,'seconds_remaining'=>10-$age];
            }
        }
        return response()->json([
            'pets'=>$consumption->count(),'consumption_24h'=>$consumption,
            'feeding_pet'=>$feedingPet,
            'identified'=>$identified,'latest'=>$latest,'portions'=>$device->food_portions,
            'rfid_seconds'=>max(5,min(120,config('chitito.rfid_enrollment_seconds'))),
        ])->header('Cache-Control','no-store');
    }

    public function index()
    {
        $device=Device::current();
        $pets=DB::table('pets')->where('device_id',$device->id)->whereNull('deleted_at')->orderBy('nombre')
            ->get(['id','nombre']);
        $tags=DB::table('pet_tags')->whereIn('pet_id',$pets->pluck('id'))->orderBy('id')->get(['id','pet_id'])->groupBy('pet_id');
        foreach ($pets as $pet) $pet->tags=$tags->get($pet->id,collect());
        return response()->json($pets)->header('Cache-Control','no-store');
    }

    private function pet(Device $device,int $id)
    {
        return DB::table('pets')->where('device_id',$device->id)->where('id',$id)->whereNull('deleted_at');
    }

    public function store(Request $request)
    {
        $device=Device::current();
        $data=$request->validate(['nombre'=>'required_without:pet_id|string|max:80',
            'pet_id'=>'sometimes|integer|min:1','operation_id'=>'required|integer|min:1']);
        try {
            $id=DB::transaction(function() use($device,$data) {
                $op=DB::table('operations')->where('device_id',$device->id)->where('id',$data['operation_id'])
                    ->where('type','rfid_enroll')->where('state','done')->lockForUpdate()->first();
                abort_unless($op && $op->rfid_uid && !$op->claimed_at &&
                    CarbonImmutable::parse($op->updated_at,'UTC')->gt(now()->subMinutes(5)),409,
                    'La lectura del llavero venció. Acércalo otra vez.');
                abort_if(DB::table('pet_tags')->where('uid',$op->rfid_uid)->exists(),409,
                    'Este llavero ya está vinculado a una mascota.');
                if (isset($data['pet_id'])) {
                    abort_unless($this->pet($device,$data['pet_id'])->lockForUpdate()->first(),404);
                    $id=$data['pet_id'];
                } else {
                    $id=DB::table('pets')->insertGetId(['device_id'=>$device->id,'nombre'=>$data['nombre'],
                        'created_at'=>now(),'updated_at'=>now()]);
                }
                DB::table('pet_tags')->insert(['pet_id'=>$id,'uid'=>$op->rfid_uid,'created_at'=>now(),'updated_at'=>now()]);
                DB::table('operations')->where('id',$op->id)->update(['claimed_at'=>now()]);
                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409,'Este llavero ya está vinculado a una mascota.');
        }
        return response()->json(['id'=>$id],201);
    }

    public function rename(Request $request, int $id)
    {
        $device=Device::current();
        $data=$request->validate(['nombre'=>'required|string|max:80']);
        abort_unless($this->pet($device,$id)->update($data+['updated_at'=>now()]),404);
        return response()->noContent();
    }

    public function unlink(int $id,int $tag)
    {
        $device=Device::current();
        DB::transaction(function() use($device,$id,$tag){
            Device::where('id',$device->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->pet($device,$id)->lockForUpdate()->first(),404);
            abort_unless(DB::table('pet_tags')->where('pet_id',$id)->where('id',$tag)->delete(),404);
            $this->clearTracking($device);
        });
        return response()->noContent();
    }

    public function remove(int $id)
    {
        $device=Device::current();
        DB::transaction(function() use($device,$id){
            Device::where('id',$device->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->pet($device,$id)->lockForUpdate()->first(),404);
            DB::table('pet_tags')->where('pet_id',$id)->delete();
            $this->pet($device,$id)->update(['deleted_at'=>now(),'updated_at'=>now()]);
            $this->clearTracking($device);
        });
        return response()->noContent();
    }

    private function clearTracking(Device $device): void
    {
        // Clear any pending attribution without resetting MQTT deduplication.
        $row=Device::findOrFail($device->id);
        $row->feeding_state=array_intersect_key($row->feeding_state??[],array_flip(['session','sequence','epoch','at']));
        $row->save();
    }

    public function portions(Request $request)
    {
        $device=Device::current();
        $values=$request->validate(['small'=>'required|integer|between:1,5000',
            'medium'=>'required|integer|gt:small|max:5000','full'=>'required|integer|gt:medium|max:5000']);
        $device->food_portions=array_map('intval',$values);
        $device->save();
        return response()->json($device->food_portions);
    }

    public function history(Request $request)
    {
        $device=Device::current();
        $data=$request->validate(['day'=>'required|date_format:Y-m-d','period'=>'required|in:day,week,month',
            'pet_id'=>'nullable|integer|min:1','page'=>'sometimes|integer|between:1,10000']);
        $zone='America/Tijuana';
        $from=CarbonImmutable::parse($data['day'],$zone)->startOfDay();
        $from=match($data['period']){'week'=>$from->startOfWeek(),'month'=>$from->startOfMonth(),default=>$from};
        $to=match($data['period']){'week'=>$from->addWeek(),'month'=>$from->addMonth(),default=>$from->addDay()};
        $query=DB::table('feeding_sessions')->where('device_id',$device->id)
            ->where('started_at','>=',$from->utc())->where('started_at','<',$to->utc());
        if (isset($data['pet_id'])) $query->where('pet_id',$data['pet_id']);
        $days=[]; $grams=0;
        foreach ((clone $query)->cursor() as $row) {
            $day=CarbonImmutable::parse($row->started_at,'UTC')->setTimezone($zone)->toDateString();
            $key=$row->pet_id??$row->identification;
            $days[$day][$key]??=['day'=>$day,'pet_id'=>$row->pet_id,'pet'=>$row->pet_name,
                'identification'=>$row->identification,'visits'=>0,'grams'=>0];
            $days[$day][$key]['visits']++;
            $days[$day][$key]['grams']+=(float)$row->consumed_grams;
            $grams+=(float)$row->consumed_grams;
        }
        ksort($days);
        $contacts=DB::table('pets')->where('device_id',$device->id)->orderBy('nombre')->get(['id','nombre','deleted_at']);
        return response()->json([
            'from'=>$from->toDateString(),'to'=>$to->subDay()->toDateString(),'total_grams'=>round($grams,2),
            'daily'=>array_merge(...array_map('array_values',array_values($days))), 'pets'=>$contacts,
            'records'=>$query->orderByDesc('started_at')->orderByDesc('id')->paginate(25),
        ])->header('Cache-Control','no-store');
    }
}
