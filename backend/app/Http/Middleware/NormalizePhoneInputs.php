<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Numéros copiés depuis WhatsApp / un répertoire : ils contiennent souvent des
 * espaces insécables (U+00A0, U+202F) ou des marques invisibles (U+200E…) que
 * la validation refusait (« ne doit contenir que des chiffres… »). Tout champ
 * de téléphone est nettoyé avant validation et enregistrement : espaces
 * spéciaux → espace simple, caractères invisibles supprimés.
 */
class NormalizePhoneInputs
{
    public function handle(Request $request, Closure $next): Response
    {
        $input = $request->all();
        $cleaned = $this->clean($input);

        if ($cleaned !== $input) {
            $request->merge($cleaned);
        }

        return $next($request);
    }

    private function clean(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->clean($value);
            } elseif (is_string($value) && is_string($key) && (str_contains($key, 'phone') || $key === 'whatsapp')) {
                $data[$key] = self::normalize($value);
            }
        }

        return $data;
    }

    public static function normalize(string $phone): string
    {
        $phone = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{FEFF}]/u', '', $phone) ?? $phone;
        $phone = preg_replace('/[\p{Zs}\t]+/u', ' ', $phone) ?? $phone;

        return trim($phone);
    }
}
