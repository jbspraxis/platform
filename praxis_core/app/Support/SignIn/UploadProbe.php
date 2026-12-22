<?php

namespace App\Support\SignIn;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException;
use Throwable;

/**
 * Bots post a file upload to the sign-in pages, which take no files. Livewire refuses it with an exception, and HQ
 * recorded that as an error of its own. It is answered 400 and not recorded, only when all of this is true:
 * a sign-in page, nobody signed in, and exactly that exception. On any other screen, or for someone signed in, it means
 * a screen of ours lacks WithFileUploads: that is a bug and is recorded as before.
 */
final class UploadProbe
{
    /** The sign-in pages, by Livewire component name: HQ, the client portal, the Taskforce tracker */
    private const SCREENS = ['hq.auth.login-terminal', 'client-os.login-matrix', 'tracker.auth.login'];

    public static function matches(Throwable $e): bool
    {
        if (! $e instanceof MissingFileUploadsTraitException
            || ! preg_match('/ on the \[([^\]]+)\] component/', $e->getMessage(), $m) || ! in_array($m[1], self::SCREENS, true)) {
            return false;
        }
        try {
            foreach (['web', 'client', 'tracker'] as $guard) {
                if (Auth::guard($guard)->check()) {
                    return false;
                }
            }
        } catch (Throwable) {
            return false; // can't tell who it is: record it
        }

        return true;
    }

    public static function answer(Throwable $e): ?JsonResponse
    {
        return self::matches($e) ? response()->json(['message' => 'This page takes no files.'], 400) : null;
    }
}
