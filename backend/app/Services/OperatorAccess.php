<?php
namespace App\Services;

use App\Models\Device;
use Illuminate\Http\Request;

class OperatorAccess
{
    public static function device(Request $request): Device
    {
        $hash=config('chitito.operator_hash');
        abort_unless(is_string($hash) && strlen($hash)===64 && $request->bearerToken() &&
            hash_equals($hash,hash('sha256',$request->bearerToken())),403,'Se requiere la credencial de operador.');
        return Device::where('identifier',config('chitito.device'))->firstOrFail();
    }
}
