<?php

namespace App\Services\Picnic;

/**
 * Which of the filterable allergens a product contains, from Picnic's allergen
 * list and the ingredients. What the texts do not settle is "unknown", never "no".
 */
class Allergens
{
    private const TRACES = '/\bkan\b[^.;]{0,200}?\bbevatten\b(?: van\b[^.;]*)?|\bbevat mogelijk\b[^.;]*/iu';

    /** Matches Picnic's allergen names as well as words in an ingredient list. */
    private const WORDS = [
        'gluten' => 'gluten(?!vrij)|tarwe|rogge|gerst|haver|spelt|kamut',
        'melk' => '(?<!kokos|kokosnoot|amandel|haver|soja|rijst)melk(?!zuur)|lactose(?!vrij)|(?<!\pL)wei(?!\pL)|wei(?:poeder|eiwit)|caseïne|caseïnaat|(?<!cacao|pinda|shea|noten|amandel)boter(?!ham)|(?<!pinda)kaas|slagroom|(?<!\pL)room|yoghurt',
        'ei' => '(?<!\pL)ei(?!\pL)|(?<!\pL)eieren|(?<!\pL)ei(?:geel|wit|poeder|dooier)|(?:kippen|scharrel)ei',
        'noten' => '(?<!aard|kokos)noten|amandel|hazelno|walno|cashew|pecan|pistache|macadamia|paranoot',
        'pinda' => 'pinda|aardno|arachide',
        'soja' => 'soja',
        'vis' => 'vis(?!\pL)|(?<!\pL)vis(?:saus|olie|gelatine|bouillon|extract|eiwit|filet)|zalm|tonijn|kabeljauw|ansjovis|haring|makreel',
        'schaaldieren' => 'schaaldier|garnaal|garnalen|krab|kreeft',
        'weekdieren' => 'weekdier|mossel|oester(?!zwam)|inktvis|octopus',
        'sesam' => 'sesam|tahin',
        'mosterd' => 'mosterd',
        'selderij' => 'selderij|selderie',
        'lupine' => 'lupine',
        'sulfiet' => 'sulfiet|zwaveldioxide',
        'varken' => 'varken|reuzel|(?<!\pL)spek(?!koek)|ontbijtspek|(?<!\pL)(?:achter|schouder|been)?ham(?!\pL)|bacon|pancetta|chorizo|prosciutto',
    ];

    /**
     * @param  array<string, mixed>|null  $details  result of PicnicClient::productDetails()
     * @return array<string, 'yes'|'maybe'|'no'|'unknown'>
     */
    public static function from(?array $details): array
    {
        $contains = implode(', ', $details['contains'] ?? []);
        $traces = implode(', ', $details['may_contain'] ?? []);
        $ingredients = (string) ($details['ingredients'] ?? '');
        $known = $contains !== '' || $ingredients !== '';

        // "Kan sporen van NOTEN bevatten" is a warning, not an ingredient.
        preg_match_all(self::TRACES, $ingredients, $warnings);
        $traces .= ', '.implode(', ', $warnings[0]);
        $ingredients = preg_replace(self::TRACES, '', $ingredients);

        $levels = [];

        foreach (self::WORDS as $key => $words) {
            $levels[$key] = match (true) {
                preg_match("/{$words}/iu", "{$contains}, {$ingredients}") === 1 => 'yes',
                preg_match("/{$words}/iu", $traces) === 1 => 'maybe',
                // Gelatine is often made of pork; Picnic does not always say of which animal.
                $key === 'varken' && preg_match('/(?<!runder|rund|vis)gelatine/iu', $ingredients) === 1 => 'maybe',
                // Pork is no legal allergen: without ingredients nothing says it is absent.
                ! $known, $key === 'varken' && trim($ingredients) === '' => 'unknown',
                default => 'no',
            };
        }

        return $levels;
    }
}
