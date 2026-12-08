<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class RejectEmojiInput
{
    public const string EMOJI_PATTERN = '/[\x{1F300}-\x{1F9FF}\x{1FA00}-\x{1FAFF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}\x{FE0F}]/u';

    /** @var list<string> */
    private const array IGNORED_KEYS = [
        '_token',
        '_method',
        'password',
        'password_confirmation',
        'current_password',
        'currentPassword',
        'deletionPassword',
        'versionDeletionPassword',
        'withdrawalPassword',
        'email_current_password',
    ];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            $errors = [];
            $this->scan($request->all(), '', $errors);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        return $next($request);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $errors
     */
    private function scan(array $data, string $prefix, array &$errors): void
    {
        foreach ($data as $key => $value) {
            $keyString = (string) $key;
            if (in_array($keyString, self::IGNORED_KEYS, true) || $value instanceof UploadedFile) {
                continue;
            }

            $path = $prefix === '' ? $keyString : $prefix.'.'.$keyString;

            if (is_array($value)) {
                $this->scan($value, $path, $errors);

                continue;
            }

            if (is_string($value) && preg_match(self::EMOJI_PATTERN, $value) === 1) {
                $errors[$path] = 'Não é permitido utilizar emojis neste campo.';
            }
        }
    }
}
