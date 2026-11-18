<?php

namespace App\Services\IntentModel;

/**
 * PHP port of dineai-ml/dineai_nlp.py: _base_normalize(), clean_text(), tokens() and
 * detect_language(). The regular expressions are the Python originals, translated by
 * PythonText::regex() so \w, \d, \s and \b keep Python's meaning.
 */
final class TextCleaner
{
    /** @var array<string, true> */
    private array $tagalog;

    /** @var array<string, true> */
    private array $english;

    /** @var array<string, true> */
    private array $neutral;

    /**
     * @param  list<string>  $tagalogWords
     * @param  list<string>  $englishWords
     * @param  list<string>  $neutralWords
     */
    public function __construct(private PythonText $py, array $tagalogWords, array $englishWords, array $neutralWords)
    {
        $this->tagalog = array_fill_keys($tagalogWords, true);
        $this->english = array_fill_keys($englishWords, true);
        $this->neutral = array_fill_keys($neutralWords, true);
    }

    public function python(): PythonText
    {
        return $this->py;
    }

    /** _base_normalize(): NFKC, lowercase, typographic quotes and dashes to ASCII. */
    public function baseNormalize(string $text): string
    {
        return strtr(PythonText::lower(PythonText::nfkc($text)), ['’' => "'", '‘' => "'", '–' => '-', '—' => '-']);
    }

    /** clean_text(): the normalisation applied before TF-IDF. */
    public function clean(string $text): string
    {
        $py = $this->py;
        $text = $this->baseNormalize($text);
        $text = $py->sub('(\d),(\d{3})\b', '$1$2', $text);
        $text = str_replace('₱', ' peso ', $text);
        $text = $py->sub('\bphp(?=\d)', 'php ', $text);
        $text = $py->sub('\bp(?=\d)', 'peso ', $text);
        $text = $py->sub('\d+(?:\.\d+)?', ' num ', $text);
        $text = $py->sub('([a-z])\1{2,}', '$1$1', $text);
        $text = $py->sub("[^\\w\\s']", ' ', $text);
        $text = str_replace('_', ' ', $text);

        return PythonText::strip($py->sub('\s+', ' ', $text));
    }

    /**
     * tokens(): words and numbers used by language detection.
     *
     * @return list<string>
     */
    public function tokens(string $text): array
    {
        return $this->py->findAll("[a-zñ']+|\\d+", $this->baseNormalize($text));
    }

    /** detect_language(): "English", "Tagalog" or "Taglish". */
    public function detectLanguage(string $text): string
    {
        $text = $this->baseNormalize($text);
        $tagalog = $english = 0;
        foreach ($this->tokens($text) as $word) {
            if (isset($this->neutral[$word]) || $this->py->isDigits($word)) {
                continue;
            }
            if (isset($this->tagalog[$word])) {
                $tagalog++;
            } elseif (isset($this->english[$word])) {
                $english++;
            }
        }

        return match (true) {
            $tagalog >= 2 && $english >= 2 => 'Taglish',
            $tagalog > $english => 'Tagalog',
            $english > $tagalog => 'English',
            $tagalog === 0 && $english === 0 => 'English',
            default => 'Taglish',
        };
    }
}
