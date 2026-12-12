<?php

namespace App\Http\Controllers\RestAPI\v1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Serves mobile-app UI translations from resources/app-lang so that new
 * languages can be added without releasing a new app version.
 *
 * - resources/app-lang/languages.json : list of extra languages
 * - resources/app-lang/{code}.json    : key => text map for that language
 *
 * The vendor app uses its own keys: pass ?app=vendor to read the same files
 * from resources/app-lang/vendor.
 */
class AppLanguageController extends Controller
{
    private function dir(): string
    {
        return resource_path(request()->query('app') === 'vendor' ? 'app-lang/vendor' : 'app-lang');
    }

    public function languages(): JsonResponse
    {
        $file = $this->dir() . '/languages.json';
        $languages = is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];

        $result = [];
        foreach ($languages as $language) {
            $code = $language['code'] ?? null;
            if ($code && preg_match('/^[a-z]{2,3}$/', $code) && is_file($this->dir() . "/{$code}.json")) {
                $language['version'] = filemtime($this->dir() . "/{$code}.json");
                $result[] = $language;
            }
        }
        return response()->json($result);
    }

    public function translations(string $code): JsonResponse
    {
        if (!preg_match('/^[a-z]{2,3}$/', $code) || !is_file($this->dir() . "/{$code}.json")) {
            return response()->json(['errors' => [['code' => 'language', 'message' => 'Language not found']]], 404);
        }
        $data = json_decode(file_get_contents($this->dir() . "/{$code}.json"), true) ?: [];
        return response()->json($data);
    }
}
