<?php

declare(strict_types=1);

namespace Drupal\liquid_leads;

use Drupal\Core\Mail\MailFormatHelper;

/**
 * Turns the outreach HTML into a readable plain-text alternative.
 */
final class HtmlToText {

  /**
   * Converts HTML to plain text, keeping link targets inline.
   */
  public static function convert(string $html): string {
    // Inline links instead of core's [1] footnotes: "text (url)", or just the
    // url when the link text is the url itself.
    $html = preg_replace_callback('#<a\s[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is', static function (array $m): string {
      $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5);
      $text = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5));
      if (str_starts_with($url, 'mailto:') && substr($url, 7) === $text) {
        $out = $text;
      }
      elseif ($text === '' || $text === $url) {
        $out = $url;
      }
      else {
        $out = "$text ($url)";
      }
      return htmlspecialchars($out, ENT_QUOTES);
    }, $html);
    // Drop images (the logo) entirely.
    $html = preg_replace('#<img\b[^>]*>#i', '', $html);
    $text = MailFormatHelper::htmlToText($html);
    // Undo core's soft wrapping ("word \n"): the mail is not format=flowed,
    // so let each paragraph be one line and the client wrap it.
    $text = preg_replace("/ +\n(?=\S)/", ' ', $text);
    // Collapse runs of blank lines left by layout tables.
    $text = preg_replace("/\n{3,}/", "\n\n", $text);
    return trim($text) . "\n";
  }

}
