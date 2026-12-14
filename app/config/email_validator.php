<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';

/**
 * Zwraca listę znanych domen tymczasowej poczty (disposable / burner email).
 *
 * @return array<string, true>
 */
function get_disposable_email_domains(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    $domains = [
        // 10 Minute Mail / TempMail / Guerrilla / Mailinator / YOPmail
        '10minutemail.com', '10minutemail.net', '10minutemail.org', '10minutemail.pl', '10minutemail.co.uk',
        '10minutemail.de', '10minutemail.be', '10minutemail.cf', '10minutemail.ga', '10minutemail.gq',
        '10mail.org', '10mail.xyz', '20minutemail.com', '20minutemail.it', '30minutemail.com',
        'tempmail.com', 'tempmail.net', 'tempmail.org', 'tempmail.de', 'tempmail.plus', 'tempmail.io',
        'temp-mail.org', 'temp-mail.io', 'temp-mail.ru', 'temp-mail.de', 'temp-mail.com',
        'tempmailo.com', 'tempmailaddress.com', 'tempr.email', 'tmpmail.org', 'tmpmail.net',
        'tempail.com', 'tempinbox.com', 'tempemail.net', 'tempemail.com', 'mytemp.email',
        'guerrillamail.com', 'guerrillamail.net', 'guerrillamail.org', 'guerrillamail.de',
        'guerrillamail.biz', 'guerrillamail.info', 'guerrillamailblock.com', 'sharklasers.com',
        'grr.la', 'pokemail.net', 'spam4.me',
        'mailinator.com', 'mailinator.net', 'mailinator.org', 'mailinator2.com', 'binkmail.com',
        'safetymail.info', 'suremail.info', 'thisisnotmyrealemail.com', 'tradermail.info',
        'yopmail.com', 'yopmail.fr', 'yopmail.net', 'cool.fr.nf', 'jetable.fr.nf', 'courriel.fr.nf',
        'moncourrier.fr.nf', 'monemail.fr.nf', 'monmail.fr.nf', 'mega.zik.dj', 'speed.1s.fr',
        // TrashMail / Throwaway / Polskie serwisy tymczasowe
        'trashmail.com', 'trashmail.net', 'trashmail.org', 'trashmail.de', 'trashmail.me',
        'trashmail.io', 'trashmail.at', 'trash-mail.com', 'trash-mail.de', 'trash2009.com',
        'throwawaymail.com', 'throwaway.email', 'mytrashmail.com',
        'koszmail.pl', 'jednorazowymail.pl', 'tymczasowymail.pl', 'tymczasowy-mail.pl', 'pocztatymczasowa.pl',
        // Popularne globalne generatory
        'maildrop.cc', 'getnada.com', 'nada.email', 'nada.ltd', 'dispostable.com',
        'fakeinbox.com', 'fakeinbox.net', 'fakemail.net', 'fakemailgenerator.com', 'emailfake.com',
        'generator.email', 'mintemail.com', 'mohmal.com', 'mohmal.im', 'mohmal.in',
        'emailondeck.com', 'burnermail.io', 'mailnesia.com', 'tmail.ws', 'tmailor.com',
        'spambog.com', 'spambog.de', 'spambog.ru', 'getairmail.com', 'mailcatch.com',
        'moakt.com', 'moakt.ws', 'moakt.cc', 'moakt.co', 'dropmail.me', 'inboxbear.com',
        'crazymailing.com', 'mail-temp.com', 'anonbox.net', 'byom.de', 'discard.email',
        'discardmail.com', 'fexbox.org', 'harakirimail.com', 'jetable.org', 'klzlk.com',
        'mailforspam.com', 'meltmail.com', 'mt2015.com', 'nospam.ze.tc', 'owlpic.com',
        'proxymail.eu', 'rcpt.at', 'spambox.us', 'spamgourmet.com', 'wegwerfmail.de',
        'wegwerfmail.net', 'wegwerfmail.org', 'wegwerfemail.de', 'zippymail.info',
        'inboxkitten.com', 'mailsac.com', 'emailtemporar.ro', 'ephemail.net', 'filzmail.com',
        'haltospam.com', 'incognitomail.org', 'instant-mail.de', 'lroid.com', 'mail.tm',
        'mail.gw', 'mail7.io', 'maildu.de', 'mailexpire.com', 'mailnull.com', 'mailshell.com',
        'mailzilla.com', 'no-spam.ws', 'nowmymail.com', 'oneoffemail.com', 'pookmail.com',
        'quickinbox.com', 'sendspamhere.com', 'sneakemail.com', 'soodonims.com',
        'spamfree24.org', 'spamherelots.com', 'spamhole.com', 'spamify.com', 'spammotel.com',
        'trbvm.com', 'trbvn.com', 'uroid.com', 'veryrealemail.com', 'mailpoof.com',
        'internxt.com', 'linshi-email.com', 'emailnax.com', 'disposablemail.com', 'burnermail.co',
        'minuteinbox.com', 'emaildrop.io', 'inboxes.com', 'tempm.com', 'tempmails.net',
    ];

    $map = array_fill_keys($domains, true);
    return $map;
}

/**
 * Zwraca domeny testowe / placeholderowe, które nigdy nie powinny przejść rejestracji.
 *
 * @return array<string, true>
 */
function get_reserved_fake_email_domains(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    $map = array_fill_keys([
        'example.com', 'example.org', 'example.net', 'example.edu', 'example.pl',
        'test.com', 'test.pl', 'test.org', 'test.net', 'mail.test',
        'fake.com', 'fake.pl', 'fake.org', 'invalid.com', 'invalid.pl',
        'localhost', 'localhost.localdomain', 'asdf.com', 'asdf.pl',
        'qwerty.com', 'qwerty.pl', 'none.com', 'null.com', 'abc.com', 'xyz.xyz',
    ], true);

    return $map;
}

/**
 * Zwraca mapę najczęstszych literówek w popularnych domenach pocztowych.
 *
 * @return array<string, string>
 */
function get_email_domain_typo_map(): array
{
    return [
        'gamil.com' => 'gmail.com',
        'gmial.com' => 'gmail.com',
        'gnail.com' => 'gmail.com',
        'gmaill.com' => 'gmail.com',
        'gmal.com' => 'gmail.com',
        'gmail.con' => 'gmail.com',
        'gmail.co' => 'gmail.com',
        'gmail.cm' => 'gmail.com',
        'gmail.pl' => 'gmail.com',
        'wp.p' => 'wp.pl',
        'wpp.pl' => 'wp.pl',
        'onet.p' => 'onet.pl',
        'onett.pl' => 'onet.pl',
        'o2.p' => 'o2.pl',
        'interia.p' => 'interia.pl',
        'outlok.com' => 'outlook.com',
        'outllok.com' => 'outlook.com',
        'hotmial.com' => 'hotmail.com',
        'hotmal.com' => 'hotmail.com',
        'yaho.com' => 'yahoo.com',
        'yahooo.com' => 'yahoo.com',
        'iclod.com' => 'icloud.com',
        'icoud.com' => 'icloud.com',
    ];
}

/**
 * Sprawdza, czy domena (lub jej domena nadrzędna) jest na czarnej liście tymczasowych skrzynek.
 */
function is_disposable_email_domain(string $domain): bool
{
    $domain = strtolower(trim($domain, ". \t\n\r\0\x0B"));
    if ($domain === '') {
        return true;
    }

    $disposable = get_disposable_email_domains();
    if (isset($disposable[$domain])) {
        return true;
    }

    // Sprawdź także subdomeny (np. xyz.mailinator.com -> mailinator.com)
    $parts = explode('.', $domain);
    $count = count($parts);
    for ($i = 1; $i <= $count - 2; $i++) {
        $parent = implode('.', array_slice($parts, $i));
        if (isset($disposable[$parent])) {
            return true;
        }
    }

    // Heurystyka dla oczywistych domen-generatorów
    $suspiciousKeywords = [
        '10minutemail', 'tempmail', 'temp-mail', 'guerrillamail', 'mailinator',
        'yopmail', 'trashmail', 'throwaway', 'fakeinbox', 'koszmail',
        'burnermail', 'disposable', 'jednorazowymail', 'tymczasowymail',
    ];
    foreach ($suspiciousKeywords as $keyword) {
        if (str_contains($domain, $keyword)) {
            return true;
        }
    }

    return false;
}

/**
 * Sprawdza, czy domena posiada aktywne rekordy DNS MX (lub A/AAAA) pozwalające odbierać pocztę.
 * W środowisku offline bez dostępu do DNS działa w trybie fail-safe (nie blokuje poprawnych domen).
 */
function email_domain_has_valid_dns(string $domain): bool
{
    $dnsEnabled = strtolower(trim(env_value('EMAIL_CHECK_DNS', '1')));
    if (in_array($dnsEnabled, ['0', 'false', 'no', 'off'], true)) {
        return true;
    }

    if (!function_exists('checkdnsrr')) {
        return true;
    }

    $asciiDomain = $domain;
    if (function_exists('idn_to_ascii')) {
        $converted = @idn_to_ascii($domain);
        if (is_string($converted) && $converted !== '') {
            $asciiDomain = $converted;
        }
    }

    $fqdn = rtrim($asciiDomain, '.') . '.';
    if (@checkdnsrr($fqdn, 'MX') || @checkdnsrr($fqdn, 'A') || @checkdnsrr($fqdn, 'AAAA')) {
        return true;
    }

    // Weryfikacja, czy resolver DNS jest w ogóle dostępny (środowisko online vs offline sandbox)
    static $dnsOnline = null;
    if ($dnsOnline === null) {
        $dnsOnline = @checkdnsrr('gmail.com.', 'MX') || @checkdnsrr('cloudflare.com.', 'A');
    }

    if (!$dnsOnline) {
        return true;
    }

    return false;
}

/**
 * Kompleksowo waliduje adres e-mail podczas rejestracji (format, fake/testowe domeny,
 * tymczasowe skrzynki typu 10minutemail, literówki domen, rekordy DNS MX).
 *
 * Zwraca komunikat błędu po polsku albo null, jeśli adres jest poprawny.
 */
function validate_registration_email(string $email, bool $checkDns = true): ?string
{
    $trimmed = trim($email);
    if ($trimmed === '') {
        return tr('Podaj adres e-mail.', 'Enter your email address.');
    }

    if (strlen($trimmed) > 255 || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
        return tr(
            'Podaj adres e-mail w poprawnym formacie, np. adres@example.com.',
            'Enter a valid email address, e.g. you@example.com.'
        );
    }

    $atPos = strrpos($trimmed, '@');
    if ($atPos === false) {
        return tr('Podaj poprawny adres e-mail.', 'Enter a valid email address.');
    }

    $localPart = substr($trimmed, 0, $atPos);
    $domain = strtolower(substr($trimmed, $atPos + 1));

    if ($localPart === '' || strlen($localPart) > 64 || strlen($domain) > 253 || !str_contains($domain, '.')) {
        return tr('Podaj adres e-mail w poprawnym formacie.', 'Enter an email address in a valid format.');
    }

    // Zarezerwowane końcówki RFC 2606 / lokalne
    $reservedTlds = ['.test', '.example', '.invalid', '.localhost', '.local', '.lan'];
    foreach ($reservedTlds as $tld) {
        if (str_ends_with($domain, $tld)) {
            return tr(
                'Podaj prawdziwy adres e-mail — adresy testowe i lokalne nie są dozwolone.',
                'Enter a real email address — test and local addresses are not allowed.'
            );
        }
    }

    // Domeny placeholderowe (example.com, fake.com, test.pl itp.)
    $reserved = get_reserved_fake_email_domains();
    if (isset($reserved[$domain])) {
        return tr(
            'Podaj prawdziwy adres e-mail — domena :domain jest zablokowana jako adres testowy.',
            'Enter a real email address — the domain :domain is blocked as a test domain.',
            ['domain' => $domain]
        );
    }

    // Tymczasowe / jednorazowe skrzynki (10minutemail, tempmail, mailinator, yopmail...)
    if (is_disposable_email_domain($domain)) {
        return tr(
            'Tymczasowe i jednorazowe adresy e-mail (np. :domain) nie są dozwolone. Użyj swojej stałej skrzynki.',
            'Temporary and disposable email addresses (e.g. :domain) are not allowed. Please use your permanent email.',
            ['domain' => $domain]
        );
    }

    // Literówki w popularnych domenach (np. gamil.com -> gmail.com)
    $typoMap = get_email_domain_typo_map();
    if (isset($typoMap[$domain])) {
        return tr(
            'Sprawdź pisownię adresu e-mail — czy chodziło Ci o @:suggestion?',
            'Check your email spelling — did you mean @:suggestion?',
            ['suggestion' => $typoMap[$domain]]
        );
    }

    // Weryfikacja istnienia domeny pocztowej w DNS (MX / A)
    if ($checkDns && !email_domain_has_valid_dns($domain)) {
        return tr(
            'Domena „:domain” nie istnieje lub nie obsługuje poczty e-mail. Sprawdź adres.',
            'The domain ":domain" does not exist or does not accept email. Please check the address.',
            ['domain' => $domain]
        );
    }

    return null;
}
