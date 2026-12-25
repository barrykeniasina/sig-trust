<?php

namespace App\Services\Wallet;

use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Get SIG Identity" (1.1.23): staff install the SIG Identity APK from SIG Workforce, without the
 * Play Store. The APK and its description (wallet.json: version, size, sha256, date) come with
 * a SIG Workforce update, in app/wallet/ on the server. The gateway serves the file itself, only when
 * the API says so (X-Accel-Redirect), so the admin setting can turn the download off once
 * Intune installs the app.
 */
class WalletDownload
{
    public const KEY = 'wallet.download_enabled';

    public const FILE = 'SIG-Identity.apk';

    /** The gateway's internal location for the APK (attendance-api.inc). */
    public const INTERNAL = '/_sig-wallet/'.self::FILE;

    public function enabled(): bool
    {
        $raw = DB::table('settings')->where('key', self::KEY)->value('value');

        return $raw === null ? true : json_decode((string) $raw) === true;
    }

    public function setEnabled(bool $on, string $actor): bool
    {
        $before = $this->enabled();
        DB::table('settings')->updateOrInsert(
            ['key' => self::KEY],
            ['value' => json_encode($on), 'updated_by' => $actor, 'updated_at' => Carbon::now('UTC')],
        );
        if ($before !== $on) {
            Audit::record($actor, 'settings.wallet_download', 'setting:'.self::KEY, ['from' => $before, 'to' => $on]);
        }

        return $on;
    }

    /**
     * The APK on the server, or null when there is none (or its description is unreadable).
     *
     * @return array{version: string, size: int, sha256: string, date: string}|null
     */
    public function apk(): ?array
    {
        $dir = rtrim((string) config('attendance.wallet.dir'), '/');
        $info = @json_decode((string) @file_get_contents($dir.'/wallet.json'), true);
        if (! is_array($info) || ! is_file($dir.'/'.self::FILE)) {
            return null;
        }
        $version = (string) ($info['version'] ?? '');
        $sha = strtolower((string) ($info['sha256'] ?? ''));
        if (! preg_match('/^[0-9A-Za-z.+-]{1,40}$/', $version) || ! preg_match('/^[0-9a-f]{64}$/', $sha)) {
            return null;
        }

        return [
            'version' => $version,
            'size' => (int) filesize($dir.'/'.self::FILE),
            'sha256' => $sha,
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($info['date'] ?? '')) ? $info['date'] : '',
        ];
    }

    /** What the "Get SIG Identity" page and the admin setting show. */
    public function describe(): array
    {
        $apk = $this->apk();
        $on = $this->enabled();

        return [
            'enabled' => $on,
            'available' => $on && $apk !== null,
            'apk' => $apk,
            'download_url' => $on && $apk ? '/attendance/api/v1/wallet-app/'.self::FILE : null,
        ];
    }
}
