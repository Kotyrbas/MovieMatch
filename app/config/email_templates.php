<?php
declare(strict_types=1);

require_once __DIR__ . '/i18n.php';

/**
 * Szablony wiadomości HTML dla MovieMatch inspirowane czystym, ciemnym stylem powiadomień Steam Guard.
 * Używają tabelarycznego layoutu z pełnym inline CSS oraz osadzonego logo (cid:moviematch-logo),
 * dzięki czemu wyświetlają się poprawnie w Gmailu, Outlooku, Apple Mail, WP, Onet i Thunderbirdzie.
 */

/**
 * Escapuje tekst do HTML w szablonie maila.
 */
function email_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/**
 * Zwraca tablicę załącznika inline z logo MovieMatch (app/assets/email-logo.png).
 *
 * @return list<array{cid: string, filename: string, mime: string, data: string}>
 */
function get_moviematch_email_logo_attachments(): array
{
    $logoPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'email-logo.png';
    if (!is_file($logoPath)) {
        return [];
    }

    $binary = @file_get_contents($logoPath);
    if (!is_string($binary) || $binary === '') {
        return [];
    }

    return [
        [
            'cid' => 'moviematch-logo',
            'filename' => 'moviematch-logo.png',
            'mime' => 'image/png',
            'data' => $binary,
        ],
    ];
}

/**
 * Renderuje główny szkielet ciemnego maila MovieMatch (styl Steam Guard).
 *
 * @param array{
 *     preheader: string,
 *     greeting: string,
 *     lead_paragraphs: list<string>,
 *     code_label?: string,
 *     code_value?: string,
 *     code_note?: string,
 *     cta_label?: string,
 *     cta_url?: string,
 *     security_paragraphs: list<string>,
 *     footer_link_label?: string,
 *     footer_link_url?: string,
 *     has_logo?: bool
 * } $data
 */
function render_moviematch_email_html(array $data): string
{
    $preheader = email_esc($data['preheader'] ?? '');
    $greeting = email_esc($data['greeting'] ?? tr('Cześć', 'Hi'));
    $hasLogo = !empty($data['has_logo']);
    $htmlLang = is_english() ? 'en' : 'pl';
    $footerTeam = email_esc(tr('Zespół MovieMatch', 'The MovieMatch Team'));
    $footerAutoNotice = email_esc(tr(
        'Ta wiadomość została wygenerowana automatycznie — prosimy na nią nie odpowiadać.',
        'This email was generated automatically — please do not reply to it.'
    ));

    $leadHtml = '';
    foreach ($data['lead_paragraphs'] as $paragraph) {
        $leadHtml .= '<p style="margin:0 0 18px 0;font-size:15px;line-height:1.65;color:#d8dbe8;">'
            . email_esc($paragraph)
            . '</p>';
    }

    $codeBlockHtml = '';
    if (!empty($data['code_value'])) {
        $codeLabel = email_esc((string) ($data['code_label'] ?? tr('Twój kod', 'Your code')));
        $codeValue = email_esc((string) $data['code_value']);
        $codeNote = !empty($data['code_note'])
            ? '<p style="margin:12px 0 0 0;font-size:13px;line-height:1.5;color:#9ea3b8;">' . email_esc((string) $data['code_note']) . '</p>'
            : '';

        $codeBlockHtml = <<<HTML
                  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 24px 0;background-color:#11131a;border:1px solid #35394a;border-radius:10px;">
                    <tr>
                      <td align="center" style="padding:22px 20px;">
                        <p style="margin:0 0 10px 0;font-size:12px;font-weight:600;letter-spacing:1.4px;text-transform:uppercase;color:#9ea3b8;">{$codeLabel}</p>
                        <p style="margin:0;font-family:'SFMono-Regular',Consolas,'Liberation Mono',Menlo,monospace;font-size:32px;font-weight:700;letter-spacing:6px;line-height:1.2;color:#b8a5ff;">{$codeValue}</p>
                        {$codeNote}
                      </td>
                    </tr>
                  </table>
HTML;
    }

    $ctaHtml = '';
    if (!empty($data['cta_label']) && !empty($data['cta_url'])) {
        $ctaLabel = email_esc((string) $data['cta_label']);
        $ctaUrl = email_esc((string) $data['cta_url']);
        $ctaHtml = <<<HTML
                  <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:6px 0 24px 0;">
                    <tr>
                      <td align="center" bgcolor="#b8a5ff" style="border-radius:10px;">
                        <a href="{$ctaUrl}" target="_blank" style="display:inline-block;padding:13px 26px;font-size:15px;font-weight:700;color:#1d1630;text-decoration:none;border-radius:10px;">{$ctaLabel}</a>
                      </td>
                    </tr>
                  </table>
HTML;
    }

    $securityHtml = '';
    foreach ($data['security_paragraphs'] as $paragraph) {
        $securityHtml .= '<p style="margin:0 0 18px 0;font-size:15px;line-height:1.65;color:#d8dbe8;">'
            . email_esc($paragraph)
            . '</p>';
    }

    $footerLinkHtml = '';
    if (!empty($data['footer_link_label']) && !empty($data['footer_link_url'])) {
        $linkLabel = email_esc((string) $data['footer_link_label']);
        $linkUrl = email_esc((string) $data['footer_link_url']);
        $footerLinkHtml = '<p style="margin:6px 0 0 0;font-size:15px;line-height:1.6;">'
            . '<a href="' . $linkUrl . '" target="_blank" style="color:#f5f5fa;text-decoration:underline;font-weight:600;">'
            . $linkLabel
            . '</a></p>';
    }

    $logoCellHtml = $hasLogo
        ? '<td width="56" valign="middle" style="padding-right:14px;"><img src="cid:moviematch-logo" width="52" height="52" alt="MovieMatch" style="display:block;border:0;outline:none;text-decoration:none;width:52px;height:52px;"></td>'
        : '';

    return <<<HTML
<!doctype html>
<html lang="{$htmlLang}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="dark">
  <meta name="supported-color-schemes" content="dark">
  <title>MovieMatch</title>
</head>
<body style="margin:0;padding:0;background-color:#101116;font-family:Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">
  <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">{$preheader}</div>

  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#101116;">
    <tr>
      <td align="center" style="padding:28px 16px 40px 16px;">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:580px;background-color:#1b1e28;border:1px solid #2e3242;border-radius:14px;">
          <tr>
            <td style="padding:36px 34px 34px 34px;">
              <!-- Nagłówek z logo MovieMatch (w stylu Steam) -->
              <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 28px 0;">
                <tr>
                  {$logoCellHtml}
                  <td valign="middle">
                    <span style="font-size:22px;font-weight:700;letter-spacing:-0.02em;color:#f5f5fa;">MovieMatch</span>
                  </td>
                </tr>
              </table>

              <!-- Powitanie -->
              <h1 style="margin:0 0 22px 0;font-size:28px;font-weight:700;line-height:1.25;letter-spacing:-0.015em;color:#c9cbdc;">{$greeting}</h1>

              <!-- Główna treść -->
              {$leadHtml}
              {$codeBlockHtml}
              {$ctaHtml}
              {$securityHtml}
              {$footerLinkHtml}

              <!-- Stopka -->
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:32px;border-top:1px solid #2e3242;">
                <tr>
                  <td style="padding-top:18px;font-size:12px;line-height:1.6;color:#858aa0;">
                    {$footerTeam} · <a href="https://moviematch.pl" target="_blank" style="color:#b8a5ff;text-decoration:none;">moviematch.pl</a><br>
                    {$footerAutoNotice}
                  </td>
                </tr>
              </table>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
}

/**
 * Buduje wiadomość HTML w stylu Steam dla weryfikacji adresu e-mail (kod XXXX-XXXX).
 */
function build_email_verification_html(
    string $username,
    string $code,
    string $verifyUrl,
    int $ttlMinutes,
    bool $hasLogo = true
): string {
    return render_moviematch_email_html([
        'preheader' => tr(
            'Twój kod weryfikacyjny MovieMatch: :code (ważny :minutes min).',
            'Your MovieMatch verification code: :code (valid for :minutes min).',
            ['code' => $code, 'minutes' => $ttlMinutes]
        ),
        'greeting' => tr('Cześć :username', 'Hi :username', ['username' => $username]),
        'lead_paragraphs' => [
            tr(
                'Wysłaliśmy kod weryfikacyjny wymagany do potwierdzenia adresu e-mail i odblokowania dostępu do Twojego konta w MovieMatch.',
                'We have sent the verification code required to confirm your email address and unlock access to your MovieMatch account.'
            ),
            tr(
                'Jeśli to Ty zakładałeś/aś konto lub logowałeś/aś się w MovieMatch, wpisz poniższy kod w oknie weryfikacji:',
                'If you just created an account or signed in to MovieMatch, enter the code below on the verification screen:'
            ),
        ],
        'code_label' => tr('Kod weryfikacyjny MovieMatch', 'MovieMatch verification code'),
        'code_value' => $code,
        'code_note' => tr(
            'Kod wygaśnie automatycznie za :minutes minut.',
            'This code will expire automatically in :minutes minutes.',
            ['minutes' => $ttlMinutes]
        ),
        'security_paragraphs' => [
            tr(
                'Jeśli nie wykonywałeś/aś tej czynności, możesz bezpiecznie zignorować tę wiadomość. Bez wpisania tego kodu nikt nie uzyska dostępu do Twojego konta.',
                'If you did not request this, you can safely ignore this email. Nobody can access your account without entering this code.'
            ),
        ],
        'footer_link_label' => tr('Otwórz stronę weryfikacji e-maila', 'Open the email verification page'),
        'footer_link_url' => $verifyUrl,
        'has_logo' => $hasLogo,
    ]);
}

/**
 * Buduje wiadomość HTML w stylu Steam dla odzyskiwania hasła (link + kod XXXX-XXXX).
 */
function build_password_reset_html(
    string $username,
    string $resetUrl,
    string $resetCode,
    int $ttlMinutes,
    bool $hasLogo = true
): string {
    return render_moviematch_email_html([
        'preheader' => tr(
            'Przywracanie hasła MovieMatch — kod: :code (ważny :minutes min).',
            'MovieMatch password recovery — code: :code (valid for :minutes min).',
            ['code' => $resetCode, 'minutes' => $ttlMinutes]
        ),
        'greeting' => tr('Cześć :username', 'Hi :username', ['username' => $username]),
        'lead_paragraphs' => [
            tr(
                'Otrzymaliśmy prośbę o zmianę hasła do Twojego konta MovieMatch.',
                'We received a request to reset the password for your MovieMatch account.'
            ),
            tr(
                'Jeśli to Ty wysłałeś/aś tę prośbę, kliknij poniższy przycisk albo wpisz ręcznie jednorazowy kod na stronie resetowania hasła:',
                'If you made this request, click the button below or manually enter this one-time code on the password reset page:'
            ),
        ],
        'code_label' => tr('Jednorazowy kod przywracania hasła', 'One-time password reset code'),
        'code_value' => $resetCode,
        'code_note' => tr(
            'Link oraz kod są ważne przez :minutes minut i działają tylko raz.',
            'The link and code are valid for :minutes minutes and can only be used once.',
            ['minutes' => $ttlMinutes]
        ),
        'cta_label' => tr('Ustaw nowe hasło', 'Set new password'),
        'cta_url' => $resetUrl,
        'security_paragraphs' => [
            tr(
                'Jeśli nie prosiłeś/aś o zresetowanie hasła, zignoruj tę wiadomość — Twoje obecne hasło pozostaje bez zmian i nikt nie ma dostępu do Twojego konta.',
                'If you did not request a password reset, you can ignore this email — your current password remains unchanged and nobody has access to your account.'
            ),
        ],
        'footer_link_label' => tr('Przejdź do formularza zmiany hasła', 'Go to the password reset form'),
        'footer_link_url' => $resetUrl,
        'has_logo' => $hasLogo,
    ]);
}
