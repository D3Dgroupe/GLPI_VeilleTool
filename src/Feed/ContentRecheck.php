<?php

/**
 * -------------------------------------------------------------------------
 * Plugin GLPI « Outils de Veille » (veilletool)
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Veilletool\Feed;

use CronTask;
use GlpiPlugin\Veilletool\Article;
use GlpiPlugin\Veilletool\Source;

/**
 * La relecture quotidienne des pages déjà reprises.
 *
 * Un avis de sécurité vit : l'éditeur complète la liste des versions
 * touchées, ajoute un correctif, signale une exploitation active. Le flux,
 * lui, n'en dit rien ou presque, et la collecte ne revient pas sur une page
 * déjà reprise ({@see FeedImporter}).
 *
 * Une fois par jour et par carte, la page des cartes récentes est donc
 * relue. La carte n'est réécrite que si le texte a changé : sa date de
 * modification garde ainsi son sens.
 *
 * Seuls les flux **actifs** dont l'option « contenu complet » est posée sont
 * concernés, et seulement les cartes dont la page a déjà été reprise.
 */
final class ContentRecheck
{
    /** Heure (fuseau de PHP) à partir de laquelle la relecture du jour démarre */
    public const START_HOUR = 6;

    /** Âge maximal, en jours, des cartes relues */
    public const MAX_AGE_DAYS = 30;

    /** Pages relues au plus par passage ; le reste suit au passage suivant */
    public const MAX_PAGES = 100;

    /**
     * Part minimale du texte en place que doit garder la nouvelle version.
     *
     * Une page d'erreur ou mal reconnue ne doit pas remplacer un avis.
     */
    private const MIN_RATIO = 0.5;

    /** Pause entre deux pages, en microsecondes, par égard pour le site */
    private const PAUSE = 200000;

    /**
     * Tâche automatique : relit les pages pas encore vues aujourd'hui.
     *
     * L'heure est contrôlée ici et non par la plage horaire de GLPI : cette
     * dernière suit l'horloge de la base, qui peut être en temps universel.
     * Un serveur éteint à l'heure dite se rattrape à son démarrage.
     *
     * @param CronTask            $task
     * @param ?\DateTimeImmutable $now     Instant courant, pour les essais
     * @param ?callable           $fetch   fn(string $url, string $selector): PageContent
     *
     * @return int 1 si des cartes ont changé, 0 sinon
     */
    public static function run(CronTask $task, ?\DateTimeImmutable $now = null, ?callable $fetch = null): int
    {
        $now ??= new \DateTimeImmutable('now');

        if ((int) $now->format('G') < self::START_HOUR) {
            return 0;
        }

        if ($fetch === null) {
            $fetcher = new FeedFetcher();
            $fetch   = static function (string $url, string $selector) use ($fetcher): PageContent {
                usleep(self::PAUSE);

                return PageContent::fetch($url, $selector, $fetcher);
            };
        }

        /** @var \DBmysql $DB */
        global $DB;

        $articles = Article::getTable();
        $sources  = Source::getTable();
        $deadline = SourceCron::batchDeadline();
        $stats    = ['changed' => 0, 'same' => 0, 'failed' => 0, 'doubtful' => 0];

        $iterator = $DB->request([
            'SELECT'     => [$articles . '.id', $sources . '.content_selector'],
            'FROM'       => $articles,
            'INNER JOIN' => [
                $sources => ['ON' => [$articles => 'plugin_veilletool_sources_id', $sources => 'id']],
            ],
            'WHERE'      => [
                $sources . '.is_active'          => 1,
                $sources . '.fetch_full_content' => 1,
                $articles . '.date_published'    => ['>=', $now->modify('-' . self::MAX_AGE_DAYS . ' days')->format('Y-m-d H:i:s')],
                ['NOT' => [$articles . '.date_content_fetched' => null]],
                ['NOT' => [$articles . '.url' => null]],
                [$articles . '.url' => ['<>', '']],
                [$articles . '.origin' => ['<>', Article::ORIGIN_MANUAL]],
                [
                    'OR' => [
                        [$articles . '.date_content_checked' => null],
                        [$articles . '.date_content_checked' => ['<', $now->format('Y-m-d 00:00:00')]],
                    ],
                ],
            ],
            // Les plus récentes d'abord : ce sont celles qui évoluent.
            'ORDER'      => [$articles . '.date_published DESC', $articles . '.id DESC'],
            'LIMIT'      => self::MAX_PAGES,
        ]);

        foreach ($iterator as $row) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }

            $stats[self::recheck((int) $row['id'], (string) ($row['content_selector'] ?? ''), $now, $fetch)]++;
        }

        if (array_sum($stats) > 0) {
            $task->log(sprintf(
                '%d page(s) relue(s) : %d modifiée(s), %d inaccessible(s), %d douteuse(s) ignorée(s).',
                array_sum($stats),
                $stats['changed'],
                $stats['failed'],
                $stats['doubtful']
            ));
        }

        $task->setVolume($stats['changed']);

        return $stats['changed'] > 0 ? 1 : 0;
    }

    /**
     * Relit la page d'une carte et la met à jour si elle a changé.
     *
     * @return string changed, same, failed ou doubtful
     */
    private static function recheck(int $articles_id, string $selector, \DateTimeImmutable $now, callable $fetch): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $article = new Article();

        if (!$article->getFromDB($articles_id)) {
            return 'failed';
        }

        $page = $fetch((string) $article->fields['url'], $selector);
        $date = $now->format('Y-m-d H:i:s');

        // Hors de `update()` : avoir regardé n'est pas avoir modifié, et la
        // date de modification de la carte ne doit pas bouger. Une page
        // inaccessible est notée aussi ; elle sera retentée demain.
        $DB->update(Article::getTable(), ['date_content_checked' => $date], ['id' => $articles_id]);

        if (!$page->isSuccess()) {
            return 'failed';
        }

        if (sha1($page->html) === (string) $article->fields['content_hash']) {
            return 'same';
        }

        $before = PageExtractor::textLength((string) $article->fields['content']);

        if (PageExtractor::textLength($page->html) < $before * self::MIN_RATIO) {
            return 'doubtful';
        }

        $saved = $article->update([
            'id'                   => $articles_id,
            'content'              => $page->html,
            'date_content_fetched' => $date,
        ]);

        return $saved ? 'changed' : 'failed';
    }
}
