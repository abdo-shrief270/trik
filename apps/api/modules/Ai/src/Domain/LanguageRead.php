<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/**
 * How a customer writes (#257): the language (ar, en), the script (arabic, latin, mixed, none), Arabic typed in Latin
 * letters (Arabizi: "3ayez", "ezayak") and the dialect the words point to (egyptian, gulf, levantine, or null when
 * nothing tells). A hint for the model and for the reply language, never a gate.
 */
final readonly class LanguageRead
{
    private const array DIALECT_WORDS = [
        'egyptian' => ['ازيك', 'ازاي', 'عايز', 'عايزه', 'عاوز', 'ايه', 'فين', 'دلوقتي', 'كده', 'امتي', 'بتاع', 'بتاعي', 'مش', 'خالص', 'حاجه', 'ليه', 'بقي', 'اوي', 'ezayak', 'ezay', '3ayez', '3ayza', 'aawez', 'eh', 'feen', 'delwa2ty', 'keda', 'msh', 'mesh', 'leh', '2wy', 'awy'],
        'gulf' => ['شلون', 'ابغي', 'ابي', 'وش', 'زين', 'حيل', 'وايد', 'شنو', 'ليش', 'جذي', 'هالحين', 'الحين', 'يبغي', 'shlon', 'abgha', 'abi', 'wesh', 'zain', 'wayed', 'shino', 'alheen'],
        'levantine' => ['شو', 'بدي', 'كيفك', 'هلق', 'منيح', 'هيك', 'ليش', 'شي', 'كتير', 'لسا', 'هون', 'وين', 'shu', 'baddi', 'bade', 'kifak', 'halla2', 'mni7', 'heik', 'ktir', 'hon', 'wen'],
    ];

    /** Common Arabizi words with no digit in them. */
    private const array ARABIZI_WORDS = ['ezayak', 'ezay', 'ana', 'enta', 'enty', 'ahlan', 'shokran', 'shukran', 'law', 'momken', 'mumkin', 'keda', 'msh', 'mesh', 'feen', 'leh', 'izzay', 'tamam', 'yalla', 'habibi', 'salam', 'el', 'bta3', 'wallahi', 'inshallah', 'baddi', 'kifak', 'shlon', 'abgha', 'taman', 'se3r', 'el7sab'];

    public function __construct(
        public string $language,
        public string $script,
        public bool $arabizi,
        public ?string $dialect,
    ) {}

    public static function of(?string $text): self
    {
        $text ??= '';
        $arabic = (int) preg_match_all('/\p{Arabic}/u', $text);
        $latin = (int) preg_match_all('/[A-Za-z]/', $text);
        $script = match (true) {
            $arabic > 0 && $latin > 0 => 'mixed',
            $arabic > 0 => 'arabic',
            $latin > 0 => 'latin',
            default => 'none',
        };
        $words = TextNormaliser::words($text);
        $arabizi = false;
        if ($latin > 0) {
            foreach ($words as $w) {
                // digits standing for Arabic letters inside a Latin word (3 ع, 7 ح, 2 ء, 5 خ, 9 ق, 6 ط)
                if (preg_match('/^(?=.*[a-z])(?=.*[235679])[a-z0-9]{2,}$/', $w) === 1 || in_array($w, self::ARABIZI_WORDS, true)) {
                    $arabizi = true;
                    break;
                }
            }
        }
        $scores = [];
        foreach (self::DIALECT_WORDS as $dialect => $list) {
            $scores[$dialect] = count(array_intersect($words, $list));
        }
        arsort($scores);
        $top = array_key_first($scores);
        $dialect = $top !== null && $scores[$top] > 0 && array_values($scores)[1] < $scores[$top] ? $top : null;
        $language = $arabic > 0 && $arabic >= $latin / 3 || $arabizi || $dialect !== null ? 'ar' : ($latin > 0 ? 'en' : 'ar');

        return new self($language, $script, $arabizi, $dialect);
    }

    /** @return array{language: string, script: string, arabizi: bool, dialect: string|null} */
    public function toArray(): array
    {
        return ['language' => $this->language, 'script' => $this->script, 'arabizi' => $this->arabizi, 'dialect' => $this->dialect];
    }
}
