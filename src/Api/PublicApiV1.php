<?php

/**
 * -------------------------------------------------------------------------
 * Plugin GLPI « Outils de Veille » (veilletool)
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Veilletool\Api;

/**
 * Interface publique de lecture, version 1.
 *
 * C'est la seule porte par laquelle un autre plugin (AIHub, par exemple)
 * lit la veille : il ne touche jamais aux tables de VeilleTool, qui peuvent
 * ainsi évoluer librement.
 *
 * Règles, garanties pour toute la 1.x :
 * - lecture seule ;
 * - droit « Cartes de veille : lecture » vérifié à chaque appel, sinon
 *   {@see AccessDenied} ;
 * - tableaux simples en retour, jamais d'objet interne ;
 * - `source_classification` toujours fourni : `public` ou `interne`
 *   (défaut). Une carte saisie à la main est toujours interne.
 *
 * Accès : {@see PublicApi::forCurrentSession()} dans une page,
 * {@see PublicApi::forUser()} hors session (tâche de fond).
 * Découverte : `Plugin::isPluginActive('veilletool')` puis
 * `interface_exists(PublicApiV1::class)` et {@see PublicApiV1::VERSION}.
 */
interface PublicApiV1
{
    public const VERSION = '1.2';

    /** Nombre maximal de cartes par appel de {@see listArticles()}. */
    public const MAX_LIMIT = 500;

    /** Longueur maximale de `content_text`, en caractères. */
    public const MAX_CONTENT_CHARS = 20000;

    /**
     * Cartes modifiées depuis `$since` (toutes si null), d'identifiant
     * supérieur à `$afterId`, par ordre d'identifiant croissant.
     *
     * Pour tout parcourir : rappeler avec le plus grand `id` reçu, jusqu'à
     * recevoir une liste vide.
     *
     * @return array<int, array{id:int, title:string, url:string, origin:string,
     *     source_id:int, source_classification:string, date_published:?string,
     *     date_mod:?string, content_complete:bool}> `content_complete`
     *     (depuis 1.1) : le texte a été repris de la page de l'article, et
     *     n'est plus le seul résumé du flux
     */
    public function listArticles(?\DateTimeInterface $since, int $afterId, int $limit): array;

    /**
     * Une carte, ou null si elle n'existe pas.
     *
     * `content_text` est le contenu en texte brut, borné à
     * {@see MAX_CONTENT_CHARS} (`content_truncated` le signale).
     * `content_hash` (SHA-256 du titre, du résumé et du texte rendus) change
     * dès que l'un d'eux change.
     *
     * @return array{id:int, title:string, summary:string, content_text:string,
     *     content_truncated:bool, url:string, origin:string, source:string,
     *     source_id:int, source_classification:string, date_published:?string,
     *     date_mod:?string, content_hash:string}|null
     */
    public function getArticle(int $id): ?array;

    /**
     * Technologies reconnues sur des cartes (500 au plus), les plus sûres
     * d'abord. Une carte sans technologie est absente du résultat.
     *
     * @param int[] $articleIds
     *
     * @return array<int, array<int, array{id:int, name:string, family:string,
     *     category:string, confidence:int, is_manual:bool}>>
     */
    public function getArticleTechnologies(array $articleIds): array;

    /**
     * Technologies suivies : une famille entière (`name` vide) ou une
     * technologie précise.
     *
     * @return array<int, array{category:string, family:string, name:string}>
     */
    public function getFollowedTechnologies(): array;

    /**
     * Depuis 1.2 : choix proposés à l'IA pour classer une carte - thèmes
     * actifs et familles du référentiel des technologies.
     *
     * @return array{themes: list<string>, families: list<string>}
     */
    public function getClassificationChoices(): array;

    /**
     * Depuis 1.2 : enregistre le classement d'une carte fait par l'IA
     * (demande de Kevin, 1.17.0) et **remplace** le précédent :
     *
     * - `themes` : noms pris dans getClassificationChoices() (les autres sont
     *   ignorés), 3 au plus ;
     * - `technologies` : noms libres (« Windows 11 »), rattachés au
     *   référentiel par VeilleTool, 8 au plus ; `families` : familles prises
     *   dans getClassificationChoices(), gardées seules si aucun nom ne s'y
     *   rattache ;
     * - `score` : intérêt de 0 à 100, `reason` : sa raison (500 caractères).
     *
     * Les technologies ajoutées à la main restent. Droit de lecture de la
     * veille exigé (même contrôle que les lectures).
     *
     * @param list<string> $themes
     * @param list<string> $technologies
     * @param list<string> $families
     *
     * @return array{themes:int, technologies:int}|null null si la carte n'existe pas
     */
    public function classify(int $id, array $themes, array $technologies, array $families, int $score, string $reason): ?array;
}
