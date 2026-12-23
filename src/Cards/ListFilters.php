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
 * Filtres de la liste proposés par d'autres plugins (AssetGuard, par exemple :
 * « seulement les veilles qui touchent notre parc »).
 *
 * Un seul appel du hook par page de liste :
 *
 *   $PLUGIN_HOOKS['veilletool_list_filters']['monplugin'] = 'ma_fonction';
 *
 *   function ma_fonction(array $param): array
 *   {
 *       // $param['users_id'] : lecteur ; $param['active'] : clé du filtre choisi ('' sinon).
 *       // Le plugin doit lui-même appliquer les droits du lecteur.
 *       $filter = [
 *           'key'   => 'monplugin_parc',          // [a-z0-9_.:-], 40 caractères au plus
 *           'label' => 'Touchent notre parc',     // court
 *           'title' => 'Texte de l\'infobulle',   // facultatif
 *       ];
 *       if ($param['active'] === 'monplugin_parc') {
 *           $filter['article_ids'] = [12, 15];    // cartes retenues ; utile seulement pour le filtre choisi
 *       }
 *       $param['filters'][] = $filter;
 *       return $param;
 *   }
 *
 * Tout ce qui revient est filtré : clé dans un format fermé, textes bornés,
 * identifiants entiers. Si le filtre choisi ne répond pas (plugin retiré,
 * hook en échec, identifiants absents), la liste est vide et un message le
 * dit : on ne montre jamais toute la veille sous l'étiquette d'un filtre.
 * Sans plugin branché, la liste s'affiche comme avant.
 */
final class ListFilters
{
    public const HOOK = 'veilletool_list_filters';

    /** Version du contrat du hook. */
    public const API_VERSION = '1.0';

    /** Filtres gardés, tous plugins confondus. */
    public const MAX_FILTERS = 5;

    /** Cartes retenues au plus par un filtre. */
    public const MAX_IDS = 5000;

    /**
     * @return array{
     *     options: array<string, array{label:string, title:string}>,
     *     article_ids: ?int[],
     *     unavailable: bool
     * } `article_ids` vaut null quand aucun filtre n'est choisi.
     */
    public static function collect(string $active, int $users_id): array
    {
        global $PLUGIN_HOOKS;

        $active = self::normalizeKey($active);
        $none   = ['options' => [], 'article_ids' => null, 'unavailable' => false];

        if (empty($PLUGIN_HOOKS[self::HOOK])) {
            return $active === '' ? $none : ['article_ids' => [], 'unavailable' => true] + $none;
        }

        try {
            $result = Plugin::doHookFunction(self::HOOK, [
                'users_id' => $users_id,
                'active'   => $active,
                'filters'  => [],
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('veilletool', sprintf("Hook %s en échec : %s\n", self::HOOK, $e->getMessage()));
            $result = [];
        }

        return self::sanitize($result['filters'] ?? null, $active);
    }

    /**
     * @return array{
     *     options: array<string, array{label:string, title:string}>,
     *     article_ids: ?int[],
     *     unavailable: bool
     * }
     */
    public static function sanitize(mixed $filters, string $active): array
    {
        $options = [];
        $ids     = null;

        foreach (is_array($filters) ? array_values($filters) : [] as $filter) {
            if (count($options) >= self::MAX_FILTERS) {
                break;
            }
            if (!is_array($filter) || !is_string($filter['label'] ?? null) || trim($filter['label']) === '') {
                continue;
            }
            $key = self::normalizeKey($filter['key'] ?? null);
            if ($key === '' || isset($options[$key])) {
                continue;
            }

            $options[$key] = [
                'label' => mb_substr(trim($filter['label']), 0, 40),
                'title' => is_string($filter['title'] ?? null) ? mb_substr(trim($filter['title']), 0, 300) : '',
            ];

            if ($key === $active && is_array($filter['article_ids'] ?? null)) {
                $ids = array_slice(array_values(array_unique(array_filter(
                    $filter['article_ids'],
                    static fn ($id): bool => is_int($id) && $id > 0
                ))), 0, self::MAX_IDS);
            }
        }

        if ($active === '') {
            return ['options' => $options, 'article_ids' => null, 'unavailable' => false];
        }

        return [
            'options'     => $options,
            'article_ids' => $ids ?? [],
            'unavailable' => $ids === null,
        ];
    }

    /** Clé d'un filtre, ou chaîne vide si elle est hors format. */
    public static function normalizeKey(mixed $key): string
    {
        return is_string($key) && preg_match('/^[a-z0-9_.:-]{1,40}$/', $key) === 1 ? $key : '';
    }
}
