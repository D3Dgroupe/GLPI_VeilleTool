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
 * Pastilles posées sur les cartes par d'autres plugins (AIHub, par exemple).
 *
 * Un seul appel du hook par page, pour toutes les cartes affichées :
 *
 *   $PLUGIN_HOOKS['veilletool_card_badges']['monplugin'] = 'ma_fonction';
 *
 *   function ma_fonction(array $param): array
 *   {
 *       // $param['article_ids'] : cartes affichées ; $param['users_id'] : lecteur.
 *       // Le plugin doit lui-même appliquer les droits du lecteur.
 *       $param['badges'][$article_id][] = [
 *           'label'   => 'Pertinente',      // court
 *           'level'   => 'pertinente',      // voir LEVELS
 *           'score'   => 72,                // 0-100, facultatif
 *           'assets'  => 3,                 // actifs concernés, facultatif
 *           'summary' => 'Texte court…',    // infobulle, facultatif
 *           'url'     => '/plugins/…',      // lien interne à GLPI, facultatif
 *       ];
 *       return $param;
 *   }
 *
 * Tout ce qui revient est filtré : champs inconnus ignorés, textes bornés,
 * niveau pris dans une liste fermée, lien limité aux pages de GLPI. Sans
 * plugin branché, ou si le hook échoue, les cartes s'affichent comme avant.
 */
final class CardBadges
{
    public const HOOK = 'veilletool_card_badges';

    /** Niveaux reconnus ; tout autre devient « indeterminee ». */
    public const LEVELS = [
        'critique', 'pertinente', 'a_surveiller', 'non_pertinente', 'indeterminee', 'en_cours', 'erreur',
    ];

    /** Pastilles gardées par carte. */
    public const MAX_PER_CARD = 3;

    /**
     * @param int[] $article_ids
     *
     * @return array<int, array<int, array{label:string, level:string, score:?int,
     *     assets:?int, summary:string, url:string}>>
     */
    public static function collect(array $article_ids, int $users_id): array
    {
        global $PLUGIN_HOOKS;

        if ($article_ids === [] || empty($PLUGIN_HOOKS[self::HOOK])) {
            return [];
        }

        try {
            $result = Plugin::doHookFunction(self::HOOK, [
                'article_ids' => array_values(array_map('intval', $article_ids)),
                'users_id'    => $users_id,
                'badges'      => [],
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('veilletool', sprintf("Hook %s en échec : %s\n", self::HOOK, $e->getMessage()));

            return [];
        }

        return self::sanitize($result['badges'] ?? null, $article_ids);
    }

    /**
     * @param mixed $badges
     * @param int[] $article_ids
     *
     * @return array<int, array<int, array{label:string, level:string, score:?int,
     *     assets:?int, summary:string, url:string}>>
     */
    public static function sanitize(mixed $badges, array $article_ids): array
    {
        if (!is_array($badges)) {
            return [];
        }

        $allowed = array_flip(array_map('intval', $article_ids));
        $clean   = [];

        foreach ($badges as $article_id => $list) {
            if (!is_int($article_id) || !isset($allowed[$article_id]) || !is_array($list)) {
                continue;
            }

            foreach (array_slice(array_values($list), 0, self::MAX_PER_CARD) as $badge) {
                if (!is_array($badge) || !is_string($badge['label'] ?? null) || trim($badge['label']) === '') {
                    continue;
                }

                $level = is_string($badge['level'] ?? null) && in_array($badge['level'], self::LEVELS, true)
                    ? $badge['level'] : 'indeterminee';

                $clean[$article_id][] = [
                    'label'   => mb_substr(trim($badge['label']), 0, 40),
                    'level'   => $level,
                    'score'   => self::boundedInt($badge['score'] ?? null, 0, 100),
                    'assets'  => self::boundedInt($badge['assets'] ?? null, 0, PHP_INT_MAX),
                    'summary' => is_string($badge['summary'] ?? null) ? mb_substr(trim($badge['summary']), 0, 300) : '',
                    'url'     => self::internalUrl($badge['url'] ?? null),
                ];
            }
        }

        return $clean;
    }

    private static function boundedInt(mixed $value, int $min, int $max): ?int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            return null;
        }

        return $value;
    }

    /**
     * Seuls les chemins relatifs à GLPI passent (« /front/… »,
     * « /plugins/… ») : ni autre site, ni « javascript: », ni « //hôte ».
     */
    private static function internalUrl(mixed $url): string
    {
        if (!is_string($url) || preg_match('#^/(?![/\\\\])[A-Za-z0-9/._~%?&=+-]*$#', $url) !== 1) {
            return '';
        }

        return mb_substr($url, 0, 500);
    }
}
