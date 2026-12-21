<?php

/**
 * -------------------------------------------------------------------------
 * Plugin GLPI « Outils de Veille » (veilletool)
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Veilletool\Cards;

use Plugin;
use Toolbox;

/**
 * Emplacement du détail d'une carte rempli par un autre plugin (AIHub, par exemple).
 *
 * Un seul appel du hook par page de détail :
 *
 *   $PLUGIN_HOOKS['veilletool_card_detail']['monplugin'] = 'ma_fonction';
 *
 *   function ma_fonction(array $param): array
 *   {
 *       // $param['article_id'] : carte affichée ; $param['users_id'] : lecteur.
 *       // Le plugin doit lui-même appliquer les droits du lecteur.
 *       $param['detail'] = [
 *           'title'    => 'Analyse IA',                  // titre du bloc
 *           'label'    => 'Pertinente',                  // pastille du bloc, facultatif
 *           'level'    => 'pertinente',                  // voir CardBadges::LEVELS
 *           'notice'   => '',                            // message orange : le bloc devient un avertissement
 *           'sections' => [[                             // contenu, dans l'ordre
 *               'title' => 'Résumé',
 *               'text'  => '…',                           // paragraphe, facultatif
 *               'items' => ['…'],                         // liste à puces, facultatif
 *               'table' => ['headers' => ['…'], 'rows' => [[['text' => '…', 'url' => '/front/…',
 *                   'chips' => [['text' => '24H2', 'tone' => 'danger']]]]]],   // 1.1 : pastilles colorées, facultatif
 *               'collapsed' => true,                     // 1.1 : section repliée (flèche), facultatif
 *           ]],
 *           'actions'  => [[                             // boutons
 *               'label' => 'Valider', 'url' => '/plugins/…', 'method' => 'post',
 *               'fields' => ['id' => '12'], 'style' => 'primary',
 *           ]],
 *       ];
 *       return $param;
 *   }
 *
 * Tout ce qui revient est filtré : champs inconnus ignorés, textes et listes bornés, liens et
 * cibles des boutons limités aux pages de GLPI, styles et méthodes pris dans des listes
 * fermées. Le gabarit échappe tout texte ; les formulaires POST portent le jeton CSRF de GLPI.
 *
 * Quand le bloc a des sections (et pas de message), l'article d'origine est replié à la fin
 * (« Article d'origine ») ; avec un message, ou sans bloc, il reste déplié.
 * Sans plugin branché, ou si le hook échoue, la page s'affiche comme avant.
 */
final class CardDetail
{
    public const HOOK = 'veilletool_card_detail';

    /** Version du contrat du hook. 1.1 : `collapsed` d'une section, `chips` (pastilles colorées) d'une cellule. */
    public const API_VERSION = '1.1';

    public const STYLES = ['primary', 'secondary', 'success', 'warning', 'danger'];

    private const MAX_SECTIONS = 12;
    private const MAX_ITEMS    = 50;
    private const MAX_COLUMNS  = 8;
    private const MAX_ROWS     = 200;
    private const MAX_ACTIONS  = 6;
    private const MAX_FIELDS   = 10;
    private const MAX_CHIPS    = 20;

    /** Couleurs des pastilles d'une cellule (1.1) : rouge, orange, vert, gris. */
    public const TONES = ['danger', 'warning', 'success', 'secondary'];

    /**
     * @return array<string, mixed>|null bloc filtré, ou null sans bloc
     */
    public static function collect(int $article_id, int $users_id): ?array
    {
        global $PLUGIN_HOOKS;

        if ($article_id <= 0 || empty($PLUGIN_HOOKS[self::HOOK])) {
            return null;
        }

        try {
            $result = Plugin::doHookFunction(self::HOOK, [
                'article_id' => $article_id,
                'users_id'   => $users_id,
                'detail'     => null,
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('veilletool', sprintf("Hook %s en échec : %s\n", self::HOOK, $e->getMessage()));

            return null;
        }

        return self::sanitize($result['detail'] ?? null);
    }

    /**
     * @return array{title:string, label:string, level:string, notice:string,
     *     sections:list<array<string, mixed>>, actions:list<array<string, mixed>>, fold_article:bool}|null
     */
    public static function sanitize(mixed $detail): ?array
    {
        if (!is_array($detail)) {
            return null;
        }

        $sections = [];
        foreach (array_slice(self::listOf($detail['sections'] ?? null), 0, self::MAX_SECTIONS) as $section) {
            if (!is_array($section)) {
                continue;
            }
            $clean = [
                'title' => self::text($section['title'] ?? null, 80),
                'text'  => self::text($section['text'] ?? null, 2000, true),
                'items' => [],
                'table' => null,
                'collapsed' => ($section['collapsed'] ?? false) === true && self::text($section['title'] ?? null, 80) !== '',
            ];
            foreach (array_slice(self::listOf($section['items'] ?? null), 0, self::MAX_ITEMS) as $item) {
                $item = self::text($item, 300);
                if ($item !== '') {
                    $clean['items'][] = $item;
                }
            }
            $clean['table'] = self::table($section['table'] ?? null);
            if ($clean['text'] !== '' || $clean['items'] !== [] || $clean['table'] !== null) {
                $sections[] = $clean;
            }
        }

        $actions = [];
        foreach (array_slice(self::listOf($detail['actions'] ?? null), 0, self::MAX_ACTIONS) as $action) {
            if (!is_array($action)) {
                continue;
            }
            $label = self::text($action['label'] ?? null, 40);
            $url   = self::internalUrl($action['url'] ?? null);
            if ($label === '' || $url === '') {
                continue;
            }
            $fields = [];
            foreach (is_array($action['fields'] ?? null) ? $action['fields'] : [] as $name => $value) {
                if (count($fields) >= self::MAX_FIELDS) {
                    break;
                }
                if (is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name) === 1 && $name !== '_glpi_csrf_token'
                    && (is_string($value) || is_int($value))) {
                    $fields[$name] = mb_substr((string) $value, 0, 4000);
                }
            }
            $actions[] = [
                'label'   => $label,
                'url'     => $url,
                'method'  => ($action['method'] ?? 'get') === 'post' ? 'post' : 'get',
                'fields'  => $fields,
                'style'   => in_array($action['style'] ?? null, self::STYLES, true) ? $action['style'] : 'secondary',
            ];
        }

        $notice = self::text($detail['notice'] ?? null, 300);
        if ($sections === [] && $notice === '') {
            return null;
        }
        $level = $detail['level'] ?? null;

        return [
            'title'        => self::text($detail['title'] ?? null, 120),
            'label'        => self::text($detail['label'] ?? null, 40),
            'level'        => is_string($level) && in_array($level, CardBadges::LEVELS, true) ? $level : 'indeterminee',
            'notice'       => $notice,
            'sections'     => $notice === '' ? $sections : [],
            'actions'      => $actions,
            'fold_article' => $notice === '' && $sections !== [],
        ];
    }

    /** @return array{headers: list<string>, rows: list<list<array{text: string, url: string}>>}|null */
    private static function table(mixed $table): ?array
    {
        if (!is_array($table)) {
            return null;
        }
        $headers = [];
        foreach (array_slice(self::listOf($table['headers'] ?? null), 0, self::MAX_COLUMNS) as $header) {
            $headers[] = self::text($header, 80);
        }
        $rows = [];
        foreach (array_slice(self::listOf($table['rows'] ?? null), 0, self::MAX_ROWS) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach (array_slice(array_values($row), 0, self::MAX_COLUMNS) as $cell) {
                $cells[] = is_array($cell)
                    ? ['text' => self::text($cell['text'] ?? null, 200), 'url' => self::internalUrl($cell['url'] ?? null), 'chips' => self::chips($cell['chips'] ?? null)]
                    : ['text' => self::text($cell, 200), 'url' => '', 'chips' => []];
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }

        return $rows === [] ? null : ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Pastilles colorées d'une cellule (1.1) : texte court et couleur prise dans TONES.
     *
     * @return list<array{text:string, tone:string}>
     */
    private static function chips(mixed $chips): array
    {
        $clean = [];
        foreach (array_slice(self::listOf($chips), 0, self::MAX_CHIPS) as $chip) {
            $text = is_array($chip) ? self::text($chip['text'] ?? null, 160) : '';
            if ($text !== '') {
                $tone = is_string($chip['tone'] ?? null) && in_array($chip['tone'], self::TONES, true) ? $chip['tone'] : 'secondary';
                $clean[] = ['text' => $text, 'tone' => $tone];
            }
        }

        return $clean;
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /** Texte borné, sans caractère de contrôle ; les retours à la ligne sont gardés si $multiline. */
    private static function text(mixed $value, int $max, bool $multiline = false): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return '';
        }
        $value = $multiline
            ? preg_replace(['/\r\n?/', '/[^\P{C}\n]+/u'], ["\n", ' '], $value)
            : preg_replace('/[\p{C}\s]+/u', ' ', $value);

        return $value === null ? '' : mb_substr(trim($value), 0, $max);
    }

    private static function internalUrl(mixed $url): string
    {
        if (!is_string($url) || preg_match('#^/(?![/\\\\])[A-Za-z0-9/._~%?&=+-]*$#', $url) !== 1) {
            return '';
        }

        return mb_substr($url, 0, 500);
    }
}
