<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Wallet\WalletDownload;
use App\Support\Audit;
use Illuminate\Http\Request;

/** "Get SIG Identity": the public download page's API, and its admin setting. */
class WalletAppController extends Controller
{
    public function __construct(private WalletDownload $wallet) {}

    /** GET /api/v1/wallet-app: public, no sign-in (the page is opened from a QR code). */
    public function show()
    {
        return $this->wallet->describe();
    }

    /** GET /api/v1/wallet-app/SIG-Identity.apk: the gateway sends the file. */
    public function download()
    {
        abort_unless($this->wallet->enabled() && $this->wallet->apk() !== null, 404);

        // nginx keeps this response's Content-Type for the file it sends: it must be the APK's.
        return response('', 200, [
            'X-Accel-Redirect' => WalletDownload::INTERNAL,
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** PUT /api/v1/settings/wallet-download {enabled} */
    public function update(Request $request)
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        $this->wallet->setEnabled((bool) $data['enabled'], Audit::actorFor($request->user()));

        return $this->wallet->describe();
    }
}
