<?php

namespace App\Services\Picnic;

/**
 * Halal / gelatine / vegan, derived from a product's own texts. Picnic has no
 * field for these, so anything the texts do not settle stays "unknown".
 */
class DietaryInfo
{
    private const ANIMAL_INGREDIENT = '/\b(?:honing|bijenwas|karmijn|cochenille|schellak|e ?120|e ?901|e ?904|wei(?:poeder|eiwit)?|(?:kip|rund|runder|varken|varkens|lam|lams|kalfs|kalkoen)[a-z]*(?:vlees|filets?|gehakt|vet))\b/iu';

    private const ANIMAL_ALLERGEN = '/^(?:melk|lactose|ei|eieren|vis|schaaldieren|weekdieren)\b/iu';

    /**
     * @param  array<string, mixed>  $details  result of PicnicResponseParser::parseDetails()
     * @return list<array{key: string, tone: 'good'|'bad'|'unknown', title: string, text: string}>
     */
    public static function from(array $details, string $name = ''): array
    {
        // Trace warnings ("Kan MELK bevatten") say nothing about the recipe itself.
        $ingredients = $details['ingredients'] === null ? null : preg_replace(
            '/\bkan\b[^.;]{0,200}?\bbevatten\b(?: van\b[^.;]*)?|\bbevat mogelijk\b[^.;]*/iu', '', $details['ingredients'],
        );
        $claims = [$name, ...$details['highlights']];
        $gelatine = self::gelatine($ingredients);

        return [
            ['key' => 'halal', ...self::halal($ingredients, $claims, $gelatine['tone'] === 'bad')],
            ['key' => 'gelatine', ...$gelatine],
            ['key' => 'vegan', ...self::vegan($ingredients, $claims, $details['contains'], $gelatine['tone'] === 'bad')],
        ];
    }

    /** @return array{tone: string, title: string, text: string} */
    private static function gelatine(?string $ingredients): array
    {
        if ($ingredients === null) {
            return self::result('unknown', 'Gelatine onbekend', 'Picnic geeft geen ingrediënten.');
        }

        $text = preg_replace('/\b(?:zonder|geen|plantaardige) gelatine\b|\bgelatinevrij\b/iu', '', $ingredients);

        if (! preg_match('/gelatine|\be ?441\b/iu', $text)) {
            return self::result('good', 'Geen gelatine', 'Staat niet in de ingrediënten.');
        }

        $source = match (true) {
            (bool) preg_match('/varkens?gelatine|gelatine[^,]{0,20}varken/iu', $text) => 'Van varken.',
            (bool) preg_match('/runder?gelatine|gelatine[^,]{0,20}rund/iu', $text) => 'Van rund.',
            (bool) preg_match('/visgelatine|gelatine[^,]{0,20}\bvis\b/iu', $text) => 'Van vis.',
            default => 'Van welk dier staat er niet bij.',
        };

        return self::result('bad', 'Bevat gelatine', $source);
    }

    /**
     * @param  list<string>  $claims
     * @return array{tone: string, title: string, text: string}
     */
    private static function halal(?string $ingredients, array $claims, bool $gelatine): array
    {
        if ($ingredients !== null && preg_match('/varken|reuzel/iu', $ingredients)) {
            return self::result('bad', 'Niet halal', 'Er staat varken in de ingrediënten.');
        }

        if ($quote = self::claim('halal', $claims)) {
            return self::result('good', 'Halal', "Volgens Picnic: “{$quote}”.");
        }

        return self::result('unknown', 'Halal niet vermeld', $gelatine
            ? 'Let op: er zit gelatine in.'
            : 'Picnic zegt er niets over.');
    }

    /**
     * @param  list<string>  $claims
     * @param  list<string>  $contains
     * @return array{tone: string, title: string, text: string}
     */
    private static function vegan(?string $ingredients, array $claims, array $contains, bool $gelatine): array
    {
        if ($gelatine) {
            return self::result('bad', 'Niet vegan', 'Bevat gelatine.');
        }

        foreach ($contains as $allergen) {
            if (preg_match(self::ANIMAL_ALLERGEN, $allergen)) {
                return self::result('bad', 'Niet vegan', 'Bevat '.mb_strtolower($allergen).'.');
            }
        }

        if ($ingredients !== null && preg_match(self::ANIMAL_INGREDIENT, $ingredients, $match)) {
            return self::result('bad', 'Niet vegan', 'Bevat '.mb_strtolower($match[0]).'.');
        }

        if ($quote = self::claim('vegan|veganistisch', $claims)) {
            return self::result('good', 'Vegan', "Volgens Picnic: “{$quote}”.");
        }

        return self::result('unknown', 'Vegan niet vermeld', 'Picnic zegt er niets over.');
    }

    /**
     * The first claim that positively uses the word, or null.
     *
     * @param  list<string>  $claims
     */
    private static function claim(string $word, array $claims): ?string
    {
        foreach ($claims as $claim) {
            if (preg_match("/\\b(?:{$word})\\b/iu", $claim) && ! preg_match("/\\b(?:niet|geen|non)[ -](?:{$word})\\b/iu", $claim)) {
                return $claim;
            }
        }

        return null;
    }

    /** @return array{tone: string, title: string, text: string} */
    private static function result(string $tone, string $title, string $text): array
    {
        return ['tone' => $tone, 'title' => $title, 'text' => $text];
    }
}
