<?php

/**
 * -------------------------------------------------------------------------
 * Plugin GLPI « Outils de Veille » (veilletool)
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Veilletool\Api;

use Glpi\DBAL\QueryExpression;
use Glpi\RichText\RichText;
use GlpiPlugin\Veilletool\Article;
use GlpiPlugin\Veilletool\Article_Technology;
use GlpiPlugin\Veilletool\FollowedTechnology;
use GlpiPlugin\Veilletool\Source;
use Session;

/**
 * Mise en œuvre de {@see PublicApiV1}.
 *
 * Le droit est revérifié à chaque appel, pas seulement à la création : un
 * droit retiré pendant une longue tâche de fond prend effet tout de suite.
 */
final class PublicApi implements PublicApiV1
{
    /**
     * @param int|null $users_id null : utilisateur de la session courante
     */
    private function __construct(private readonly ?int $users_id)
    {
    }

    /** Pour une page : droits de l'utilisateur connecté. */
    public static function forCurrentSession(): PublicApiV1
    {
        return new self(null);
    }

    /** Hors session (tâche de fond) : droits d'un utilisateur donné. */
    public static function forUser(int $users_id): PublicApiV1
    {
        return new self($users_id);
    }

    public function listArticles(?\DateTimeInterface $since, int $afterId, int $limit): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $this->assertCanRead();

        $where = ['id' => ['>', max(0, $afterId)]];
        if ($since !== null) {
            $where['date_mod'] = ['>=', $since->format('Y-m-d H:i:s')];
        }

        $rows = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'name', 'url', 'origin', 'plugin_veilletool_sources_id',
                    'date_published', 'date_mod', 'date_content_fetched'],
                'FROM'   => Article::getTable(),
                'WHERE'  => $where,
                'ORDER'  => ['id ASC'],
                'LIMIT'  => max(1, min(self::MAX_LIMIT, $limit)),
            ]) as $row
        ) {
            $rows[] = $row;
        }

        $classifications = Source::getClassificationsFor(array_column($rows, 'plugin_veilletool_sources_id'));

        return array_map(fn(array $row): array => [
            'id'                    => (int) $row['id'],
            'title'                 => (string) $row['name'],
            'url'                   => (string) $row['url'],
            'origin'                => (string) $row['origin'],
            'source_id'             => (int) $row['plugin_veilletool_sources_id'],
            'source_classification' => self::classify($row, $classifications),
            'date_published'        => $row['date_published'] !== null ? (string) $row['date_published'] : null,
            'date_mod'              => $row['date_mod'] !== null ? (string) $row['date_mod'] : null,
            'content_complete'      => $row['date_content_fetched'] !== null,
        ], $rows);
    }

    public function getArticle(int $id): ?array
    {
        $this->assertCanRead();

        $article = new Article();
        if ($id <= 0 || !$article->getFromDB($id)) {
            return null;
        }
        $row = $article->fields;

        $sources_id      = (int) $row['plugin_veilletool_sources_id'];
        $classifications = Source::getClassificationsFor([$sources_id]);

        $title   = (string) $row['name'];
        $summary = self::toText((string) ($row['summary'] ?? ''));
        $content = self::toText((string) ($row['content'] ?? ''));
        if ($content === '') {
            $content = $summary;
        }
        $truncated = mb_strlen($content) > self::MAX_CONTENT_CHARS;
        if ($truncated) {
            $content = mb_substr($content, 0, self::MAX_CONTENT_CHARS);
        }

        return [
            'id'                    => (int) $row['id'],
            'title'                 => $title,
            'summary'               => $summary,
            'content_text'          => $content,
            'content_truncated'     => $truncated,
            'url'                   => (string) $row['url'],
            'origin'                => (string) $row['origin'],
            'source'                => $sources_id > 0 ? Source::getDisplayName($sources_id) : '',
            'source_id'             => $sources_id,
            'source_classification' => self::classify($row, $classifications),
            'date_published'        => $row['date_published'] !== null ? (string) $row['date_published'] : null,
            'date_mod'              => $row['date_mod'] !== null ? (string) $row['date_mod'] : null,
            'content_hash'          => hash('sha256', $title . "\n" . $summary . "\n" . $content),
        ];
    }

    public function getArticleTechnologies(array $articleIds): array
    {
        $this->assertCanRead();

        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $articleIds)))), 0, 500);

        $result = [];
        foreach (Article_Technology::getForArticles($ids) as $articles_id => $technologies) {
            foreach ($technologies as $technology) {
                $result[(int) $articles_id][] = [
                    'id'         => (int) $technology['id'],
                    'name'       => (string) $technology['label'],
                    'family'     => (string) $technology['famille'],
                    'category'   => (string) $technology['categorie'],
                    'confidence' => (int) $technology['confidence'],
                    'is_manual'  => (bool) $technology['is_manual'],
                ];
            }
        }

        return $result;
    }

    public function getFollowedTechnologies(): array
    {
        $this->assertCanRead();

        FollowedTechnology::invalidate();

        return array_map(static fn(array $row): array => [
            'category' => $row['categorie'],
            'family'   => $row['famille'],
            'name'     => $row['name'],
        ], FollowedTechnology::getAll());
    }

    /**
     * Une carte saisie à la main, ou dont la source a disparu, est interne :
     * seul un flux explicitement déclaré public peut sortir.
     *
     * @param array<string, mixed> $row
     * @param array<int, string>   $classifications
     */
    private static function classify(array $row, array $classifications): string
    {
        $sources_id = (int) $row['plugin_veilletool_sources_id'];

        if ($sources_id <= 0 || (string) $row['origin'] === Article::ORIGIN_MANUAL) {
            return Source::CLASSIFICATION_INTERNAL;
        }

        return $classifications[$sources_id] ?? Source::CLASSIFICATION_INTERNAL;
    }

    private static function toText(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $text = RichText::getTextFromHtml($html, false, true);

        return trim((string) preg_replace('/[ \t]+/u', ' ', $text));
    }

    private function assertCanRead(): void
    {
        $allowed = $this->users_id === null
            ? Session::haveRight(Article::$rightname, READ)
            : self::userCanRead($this->users_id);

        if (!$allowed) {
            throw new AccessDenied('Lecture de la veille non autorisée.');
        }
    }

    /**
     * Le compte est actif, non supprimé, et l'un de ses profils porte le
     * droit de lecture des cartes. Les cartes n'étant pas rattachées à une
     * entité, ce droit suffit.
     */
    private static function userCanRead(int $users_id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($users_id <= 0) {
            return false;
        }

        $user = $DB->request([
            'SELECT' => ['is_active', 'is_deleted'],
            'FROM'   => 'glpi_users',
            'WHERE'  => ['id' => $users_id],
        ])->current();
        if ($user === null || (int) $user['is_active'] !== 1 || (int) $user['is_deleted'] !== 0) {
            return false;
        }

        $row = $DB->request([
            'COUNT'      => 'cpt',
            'FROM'       => 'glpi_profiles_users AS pu',
            'INNER JOIN' => [
                'glpi_profilerights AS pr' => ['ON' => ['pr' => 'profiles_id', 'pu' => 'profiles_id']],
            ],
            'WHERE'      => [
                'pu.users_id' => $users_id,
                'pr.name'     => Article::$rightname,
                new QueryExpression(sprintf('(`pr`.`rights` & %d) = %d', READ, READ)),
            ],
        ])->current();

        return (int) ($row['cpt'] ?? 0) > 0;
    }
}
