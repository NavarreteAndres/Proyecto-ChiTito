<?php
namespace App\Services;

use App\Models\Device;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class OperatorAccess
{
    private const COOKIE = '__Host-chitito-access';
    private const MINUTES = 10080;

    private static function bearer(Request $request, string $hash): bool
    {
        $token = $request->bearerToken();
        return $token !== null && hash_equals($hash, hash('sha256', $token));
    }

    public static function device(Request $request): Device
    {
        $hash = config('chitito.operator_hash');
        abort_unless(is_string($hash) && strlen($hash) === 64, 403, 'Navegador sin acceso.');
        if (!self::bearer($request, $hash)) {
            $sealed = $request->cookie(self::COOKIE);
            $ticket = null;
            if (is_string($sealed)) {
                try { $ticket = json_decode(Crypt::decryptString($sealed), true); }
                catch (DecryptException) {}
            }
            abort_unless(is_array($ticket) && is_string($ticket['hash'] ?? null)
                && hash_equals($hash, $ticket['hash']) && ($ticket['until'] ?? 0) > now()->timestamp,
                403, 'Navegador sin acceso.');
            if (!$request->isMethodSafe()) self::sameOrigin($request);
        }
        return Device::where('identifier', config('chitito.device'))->firstOrFail();
    }

    private static function sameOrigin(Request $request): void
    {
        abort_unless($request->headers->get('Origin') === $request->getSchemeAndHttpHost(), 403);
    }

    public function start(Request $request)
    {
        $hash = config('chitito.operator_hash');
        abort_unless(is_string($hash) && strlen($hash) === 64 && self::bearer($request, $hash), 403);
        $ticket = Crypt::encryptString(json_encode(['hash'=>$hash, 'until'=>now()->addMinutes(self::MINUTES)->timestamp], JSON_THROW_ON_ERROR));
        return response()->noContent()->cookie(self::COOKIE, $ticket, self::MINUTES, '/', null, true, true, false, 'strict')
            ->header('Cache-Control', 'no-store');
    }

    public function end(Request $request)
    {
        self::sameOrigin($request);
        return response()->noContent()->cookie(self::COOKIE, '', -1, '/', null, true, true, false, 'strict')
            ->header('Cache-Control', 'no-store');
    }
}
