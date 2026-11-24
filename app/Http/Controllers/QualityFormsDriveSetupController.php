<?php

namespace App\Http\Controllers;

use App\Services\QualityFormDriveOAuthProvider;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;

class QualityFormsDriveSetupController extends Controller
{
    private const SCOPE = 'https://www.googleapis.com/auth/drive.file';
    private const SESSION = 'quality_forms_drive_setup';

    public function start(Request $request)
    {
        abort_unless($request->user()->canImportQualityForms(), 403);
        $embedded = $request->boolean('embedded');
        abort_unless(
            config('quality_forms.drive.folder_id') && config('services.google.client_id')
            && (! $embedded || (config('quality_forms.drive.project_number') && config('quality_forms.drive.picker_key')))
            && config('services.google.client_secret'),
            503,
            'Google Drive setup configuration is incomplete.'
        );

        $request->session()->put(self::SESSION, [
            'user' => $request->user()->getKey(),
            'expires' => now()->addMinutes(20)->timestamp,
            'embedded' => $embedded,
        ]);

        $provider = $this->provider()->enablePKCE();
        if ($embedded) {
            return $provider->scopes([self::SCOPE])
                ->with(['access_type' => 'offline', 'prompt' => 'consent select_account'])->redirect();
        }

        return $provider->setScopes([self::SCOPE])->with([
            'access_type' => 'offline',
            'prompt' => 'consent',
            'trigger_onepick' => 'true',
            'allow_folder_selection' => 'true',
            'file_ids' => config('quality_forms.drive.folder_id'),
        ])->redirect();
    }

    public function callback(Request $request)
    {
        $setup = $this->setup($request);
        if (isset($setup['access'], $setup['refresh'])) {
            return to_route('quality-forms.drive-setup.folder')->header('Cache-Control', 'private, no-store');
        }
        abort_if($request->filled('error'), 422, 'Restart the Drive setup and approve access.');
        if (array_key_exists('embedded', $setup) && ! $setup['embedded']) {
            return $this->finishRedirectPicker($request, $setup);
        }
        try {
            $google = $this->provider()->enablePKCE()->user();
        } catch (InvalidStateException | GuzzleException) {
            abort(422, 'Google authorization could not be verified. Start Drive setup again.');
        }
        abort_unless(in_array(self::SCOPE, $google->approvedScopes ?? [], true)
            && $google->token && $google->refreshToken && ($google->user['email_verified'] ?? false),
            422, 'Google did not grant ongoing access to selected Drive files.');

        $request->session()->put(self::SESSION, $setup + [
            'access' => Crypt::encryptString($google->token),
            'refresh' => Crypt::encryptString($google->refreshToken),
            'email' => $google->getEmail(),
        ]);

        return to_route('quality-forms.drive-setup.folder')->header('Cache-Control', 'private, no-store');
    }

    private function finishRedirectPicker(Request $request, array $setup)
    {
        try {
            $picked = $request->query('picked_file_ids');
            abort_unless(is_string($picked) && $picked === config('quality_forms.drive.folder_id'),
                422, 'Google did not return the configured destination folder. Start setup again and select that folder.');
            $credentials = $this->provider()->enablePKCE()->exchangePickerCode();
        } catch (InvalidStateException | GuzzleException) {
            abort(422, 'Google authorization could not be verified. Start Drive setup again.');
        }
        abort_unless(in_array(self::SCOPE, preg_split('/\s+/', $credentials['scope'] ?? ''), true)
            && ! empty($credentials['access_token']) && ! empty($credentials['refresh_token']),
            422, 'Google did not grant ongoing access to the selected folder.');

        $setup['access'] = Crypt::encryptString($credentials['access_token']);
        $setup['refresh'] = Crypt::encryptString($credentials['refresh_token']);
        $this->saveConnection($request, $setup, null);

        return to_route('quality-forms')->with('quality_forms_drive_status', 'Google Drive folder authorization saved. Upload permission verified.')
            ->header('Cache-Control', 'private, no-store');
    }

    public function folder(Request $request)
    {
        $setup = $this->setup($request);
        abort_unless(isset($setup['access'], $setup['refresh']), 403, 'Finish Google authorization first.');

        return response()->view('personal.quality-forms-drive-setup', [
            'accessToken' => Crypt::decryptString($setup['access']),
            'email' => $setup['email'],
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function approve(Request $request)
    {
        $setup = $this->setup($request);
        abort_unless(isset($setup['access'], $setup['refresh']), 403);
        $folderId = (string) config('quality_forms.drive.folder_id');
        abort_unless($request->input('folder') === $folderId, 422, 'Select the QAMS destination folder.');
        $key = $request->validate(['resource_key' => ['nullable', 'string', 'max:150', 'regex:/^[A-Za-z0-9_\-]+$/D']])['resource_key']
            ?? $setup['resource_key'] ?? null;
        if ($key !== null) {
            $setup['resource_key'] = $key;
            $request->session()->put(self::SESSION, $setup);
        }
        $this->saveConnection($request, $setup, $key);

        return response()->json(['message' => 'Folder authorization saved and upload permission verified.']);
    }

    private function saveConnection(Request $request, array $setup, ?string $key): void
    {
        $folderId = (string) config('quality_forms.drive.folder_id');
        $token = Crypt::decryptString($setup['access']);
        try {
            $client = Http::withToken($token)->acceptJson()->timeout(15);
            if ($key !== null) {
                $client->withHeaders(['X-Goog-Drive-Resource-Keys' => $folderId.'/'.$key]);
            }
            $response = $client->get('https://www.googleapis.com/drive/v3/files/'.rawurlencode($folderId), [
                    'fields' => 'id,mimeType,trashed,capabilities(canAddChildren)',
                    'supportsAllDrives' => 'true',
                ]);
        } catch (ConnectionException) {
            abort(503, 'Google Drive did not respond. Try selecting the folder again.');
        }
        abort_if($response->status() === 401, 422, 'Google authorization expired. Generate a new setup link and try again.');
        abort_if($response->status() === 404, 422,
            'Google returned “folder not found” for the authorized account. Open the destination in Drive to confirm this account can access it, then use Choose destination folder.');
        abort_if($response->status() === 403, 422,
            'Google denied access to the folder. Check that the Drive API is enabled and your Google Workspace permits QAMS to access Drive.');
        abort_unless($response->successful() && $response->json('id') === $folderId
            && $response->json('mimeType') === 'application/vnd.google-apps.folder' && ! $response->json('trashed')
            && $response->json('capabilities.canAddChildren') === true,
            422, 'QAMS could not verify upload permission for this folder.');

        $saved = Storage::disk('local')->put('quality-forms-drive/connection.enc', Crypt::encryptString(json_encode([
            'folder_id' => $folderId,
            'email' => $setup['email'] ?? null,
            'refresh_token' => Crypt::decryptString($setup['refresh']),
            'resource_key' => $key,
        ], JSON_THROW_ON_ERROR)), ['visibility' => 'private']);
        abort_unless($saved, 500, 'Could not save the Drive authorization.');
        $request->session()->forget(self::SESSION);

    }

    private function setup(Request $request): array
    {
        abort_unless($request->user()->canImportQualityForms(), 403);
        $setup = $request->session()->get(self::SESSION, []);
        abort_unless(($setup['user'] ?? null) === $request->user()->getKey()
            && ($setup['expires'] ?? 0) >= time(), 403, 'This Drive setup session has expired.');

        return $setup;
    }

    private function provider(): QualityFormDriveOAuthProvider
    {
        return Socialite::buildProvider(QualityFormDriveOAuthProvider::class, [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect' => rtrim(config('app.url'), '/').'/quality-forms/drive-setup/callback',
        ]);
    }
}
