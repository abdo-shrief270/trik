<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

/**
 * The website chat button's script (#139): a floating WhatsApp button, drawn with DOM calls only (no inline styles or
 * scripts, nothing else loaded, no cookies or storage), so a strict Content-Security-Policy only needs
 * `script-src <api domain>`. The settings are embedded as JSON (escaped for a script); text is set with textContent.
 */
final class ButtonScript
{
    /** @param array{url: string, position: string, colour: string, greeting: array{ar: string|null, en: string|null}, language: string} $config */
    public static function render(array $config): string
    {
        $json = json_encode($config, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return <<<JS
            /* Trik website chat button (https://trik.chat). No cookies, no tracking: a link to WhatsApp. */
            (function () {
              'use strict';
              var c = {$json};
              if (window.__trikChatButton) return;
              window.__trikChatButton = true;
              function draw() {
                var page = (document.documentElement.lang || navigator.language || 'ar').toLowerCase();
                var lang = c.language === 'auto' ? (page.indexOf('en') === 0 ? 'en' : 'ar') : c.language;
                var text = c.greeting[lang] || c.greeting[lang === 'ar' ? 'en' : 'ar'] || '';
                var colours = { green: ['#25D366', '#FFFFFF'], dark: ['#111827', '#FFFFFF'], light: ['#FFFFFF', '#128C7E'] };
                var col = colours[c.colour] || colours.green;
                var side = c.position === 'left' ? 'left' : 'right';
                var wrap = document.createElement('div');
                var s = wrap.style;
                s.position = 'fixed'; s.bottom = '20px'; s[side] = '20px'; s.zIndex = '2147483000';
                s.display = 'flex'; s.flexDirection = 'column'; s.alignItems = side === 'left' ? 'flex-start' : 'flex-end'; s.gap = '8px';
                s.fontFamily = 'system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif';
                if (text) {
                  var bubble = document.createElement('div');
                  bubble.textContent = text;
                  bubble.dir = lang === 'ar' ? 'rtl' : 'ltr';
                  var b = bubble.style;
                  b.background = '#FFFFFF'; b.color = '#111827'; b.padding = '10px 14px'; b.borderRadius = '12px';
                  b.boxShadow = '0 4px 16px rgba(0,0,0,.15)'; b.maxWidth = '240px'; b.fontSize = '14px'; b.lineHeight = '1.45';
                  wrap.appendChild(bubble);
                }
                var a = document.createElement('a');
                a.href = c.url + '&l=' + lang;
                a.target = '_blank';
                a.rel = 'noopener noreferrer';
                a.setAttribute('aria-label', lang === 'ar' ? 'تواصل معنا على WhatsApp' : 'Chat with us on WhatsApp');
                var l = a.style;
                l.width = '56px'; l.height = '56px'; l.borderRadius = '50%'; l.background = col[0];
                l.display = 'flex'; l.alignItems = 'center'; l.justifyContent = 'center';
                l.boxShadow = '0 4px 16px rgba(0,0,0,.2)';
                if (c.colour === 'light') l.border = '1px solid #E5E7EB';
                var ns = 'http://www.w3.org/2000/svg';
                var svg = document.createElementNS(ns, 'svg');
                svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('width', '28'); svg.setAttribute('height', '28'); svg.setAttribute('aria-hidden', 'true');
                var path = document.createElementNS(ns, 'path');
                path.setAttribute('fill', col[1]);
                path.setAttribute('d', 'M12 2C6.48 2 2 6.03 2 11c0 2.4 1.05 4.58 2.77 6.2L4 22l4.93-1.6c.98.29 2.01.45 3.07.45 5.52 0 10-4.03 10-9.05S17.52 2 12 2zm4.4 12.6c-.2.55-1.12 1.05-1.56 1.1-.4.05-.9.07-1.45-.1-.33-.1-.76-.25-1.3-.48-2.3-1-3.8-3.3-3.9-3.46-.12-.15-.93-1.24-.93-2.36 0-1.12.58-1.67.8-1.9.2-.22.45-.28.6-.28h.43c.14 0 .33-.05.5.38.2.45.65 1.57.7 1.68.06.12.1.25.02.4-.08.15-.12.25-.23.38-.12.13-.24.3-.35.4-.12.12-.24.25-.1.48.13.23.6.98 1.28 1.6.88.78 1.62 1.02 1.85 1.13.23.12.37.1.5-.06.14-.15.58-.67.73-.9.15-.23.3-.2.52-.12.2.08 1.33.63 1.56.74.23.12.38.17.43.27.06.1.06.55-.14 1.1z');
                svg.appendChild(path);
                a.appendChild(svg);
                wrap.appendChild(a);
                document.body.appendChild(wrap);
              }
              if (document.body) draw(); else document.addEventListener('DOMContentLoaded', draw);
            })();

            JS;
    }
}
