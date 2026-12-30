<?php

declare(strict_types=1);

namespace Imagine\Sites\Production;

use InvalidArgumentException;

/** Only first-party inert previews. Contact data comes from the project, never AI copy. */
final readonly class PrivacyNotice
{
    public function __construct(public string $controller, public string $contact)
    {
        if (trim($controller) === '' || strlen($controller) > 180 || !mb_check_encoding($controller, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f<>]/', $controller) || strlen($contact) > 254
            || !filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid project privacy profile.');
        }
    }

    public static function footer(?self $profile): string
    {
        $text = $profile === null
            ? 'Cadastro pendente. Informe o responsável e o canal de privacidade antes da entrega.'
            : 'Responsável pelo tratamento de dados — '.htmlspecialchars($profile->controller, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                .'. Para consultar seus dados ou solicitar alterações, escreva para '
                .htmlspecialchars($profile->contact, ENT_QUOTES | ENT_HTML5, 'UTF-8').'.';
        return '<div class="site-privacy">'
            .'<nav aria-label="Privacidade"><a href="#privacidade">Política de Privacidade</a>'
            .'<a href="#preferencias">Preferências de cookies</a></nav>'
            .'<h2 id="privacidade">Política de Privacidade</h2><p>'.$text.'</p>'
            .'<p>Esta prévia não coleta formulários nem envia informações a terceiros.</p>'
            .'<h2 id="preferencias">Preferências de cookies</h2>'
            .'<p>Esta página não grava cookies nem usa recursos opcionais. Não há preferências a autorizar.</p></div>';
    }

    public static function present(string $html): bool
    {
        foreach (['<footer>', '<div class="site-privacy">', 'id="privacidade"', 'id="preferencias"',
                  '<a href="#privacidade">Política de Privacidade</a>', '<a href="#preferencias">Preferências de cookies</a>'] as $fragment) {
            if (substr_count($html, $fragment) !== 1) return false;
        }
        $start = strpos($html, '<div class="site-privacy">');
        if ($start < strpos($html, '<footer>')) return false;
        $suffix = substr($html, $start);
        if ($suffix === self::footer(null).'</div></footer>'."\n</body>\n</html>") return true;
        if (!preg_match('~<p>Responsável pelo tratamento de dados — ([^<>]+)\. Para consultar seus dados ou solicitar alterações, escreva para ([^<>]+)\.</p>~u', $suffix, $m)) return false;
        try {
            $profile = new self(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        } catch (InvalidArgumentException) {
            return false;
        }
        return $suffix === self::footer($profile).'</div></footer>'."\n</body>\n</html>";
    }
}
