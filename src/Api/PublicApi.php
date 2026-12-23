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
use GlpiPlugin\Veilletool\Article_Category;
use GlpiPlugin\Veilletool\Article_Technology;
use GlpiPlugin\Veilletool\Category;
use GlpiPlugin\Veilletool\Technology;
use GlpiPlugin\Veilletool\TechnologyMatcher;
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
            'source_classification' => self::sourceClassification($row, $classifications),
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
            'source_classification' => self::sourceClassification($row, $classifications),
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
    private static function sourceClassification(array $row, array $classifications): string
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

    public function getClassificationChoices(): array
    {
        $this->assertCanRead();

        return [
            'themes'   => array_values(array_unique(array_column(Category::getActiveCategories(), 'name'))),
            'families' => self::families(),
        ];
    }

    public function classify(int $id, array $themes, array $technologies, array $families, int $score, string $reason): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $this->assertCanRead();
        if ($id <= 0 || countElementsInTable(Article::getTable(), ['id' => $id]) === 0) {
            return null;
        }

        // Thèmes : seulement ceux qui existent et sont actifs.
        $byName = [];
        foreach (Category::getActiveCategories() as $category) {
            $byName[mb_strtolower($category['name'])] = $category['id'];
        }
        $themeIds = [];
        foreach (array_slice(array_values(array_filter($themes, 'is_string')), 0, 3) as $name) {
            if (isset($byName[mb_strtolower(trim($name))])) {
                $themeIds[] = $byName[mb_strtolower(trim($name))];
            }
        }
        Article_Category::setCategories($id, array_values(array_unique($themeIds)));

        // Technologies : chaque nom donné par l'IA est rattaché au référentiel
        // par le code ; une famille choisie sans nom rattaché est gardée seule.
        $matcher = TechnologyMatcher::getInstance();
        $targets = [];
        foreach (array_slice(array_values(array_filter($technologies, 'is_string')), 0, 8) as $name) {
            $name  = trim((string) preg_replace('/\s+/u', ' ', mb_substr($name, 0, 120)));
            $found = $matcher->matchText($name);
            foreach ($found as $t) {
                $targets[$t['categorie'] . '|' . $t['famille'] . '|' . $t['name']] = $t;
            }
            // Le référentiel ne connaît souvent que des versions précises (« Windows 11 24H2 ») : un nom plus
            // général donné par l'IA (« Windows 11 ») est rangé, tel qu'écrit, dans la famille de ces entrées. Le
            // camembert peut alors descendre de « Windows - Client » à « Windows 10 », « Windows 11 ».
            if (array_filter($found, static fn (array $t): bool => $t['name'] !== '') === []) {
                $t = self::familyOfPrefix($name);
                if ($t !== null) {
                    $targets[$t['categorie'] . '|' . $t['famille'] . '|' . $t['name']] = $t;
                }
            }
        }
        $knownFamilies = array_flip(array_map('mb_strtolower', self::families()));
        $covered = array_flip(array_map(static fn (array $t): string => mb_strtolower($t['famille']), $targets));
        foreach (array_slice(array_values(array_filter($families, 'is_string')), 0, 5) as $family) {
            $key = mb_strtolower(trim($family));
            if (isset($knownFamilies[$key]) && !isset($covered[$key])) {
                foreach (self::familyEntries(trim($family)) as $t) {
                    $targets[$t['categorie'] . '|' . $t['famille'] . '|'] = $t;
                }
            }
        }
        $links = Article_Technology::setForArticle($id, array_values($targets));

        $DB->update(Article::getTable(), [
            'score_ai'        => max(0, min(100, $score)),
            'score_reason'    => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $reason)), 0, 500),
            'date_classified' => date('Y-m-d H:i:s'),
        ], ['id' => $id]);

        return ['themes' => count($themeIds), 'technologies' => $links['links']];
    }

    /**
     * Famille des entrées du référentiel dont le nom commence par `$name` suivi d'un espace (« Windows 11 » →
     * « Windows 11 24H2 », « Windows 11 25H2 »…), la plus fréquente ; null si aucune.
     *
     * @return array{categorie:string, famille:string, name:string, confidence:int}|null
     */
    private static function familyOfPrefix(string $name): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (mb_strlen($name) < 3) {
            return null;
        }
        $row = $DB->request([
            'SELECT' => ['categorie', 'famille', 'COUNT' => 'id AS cpt'],
            'FROM'   => Technology::getTable(),
            'WHERE'  => ['name' => ['LIKE', addcslashes($name, '%_\\') . ' %']],
            'GROUPBY' => ['categorie', 'famille'],
            'ORDER'  => ['cpt DESC'],
            'LIMIT'  => 1,
        ])->current();

        return $row === null ? null : [
            'categorie' => (string) $row['categorie'], 'famille' => (string) $row['famille'], 'name' => mb_substr($name, 0, 190), 'confidence' => 70,
        ];
    }

    /** @return list<string> familles du référentiel */
    private static function families(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $out = [];
        foreach ($DB->request(['SELECT' => ['famille'], 'DISTINCT' => true, 'FROM' => Technology::getTable(), 'WHERE' => ['NOT' => ['famille' => '']], 'ORDER' => ['famille ASC']]) as $row) {
            $out[] = (string) $row['famille'];
        }

        return $out;
    }

    /** @return list<array{categorie:string, famille:string, name:string, confidence:int}> */
    private static function familyEntries(string $family): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $out = [];
        foreach ($DB->request(['SELECT' => ['categorie', 'famille'], 'DISTINCT' => true, 'FROM' => Technology::getTable(), 'WHERE' => ['famille' => $family]]) as $row) {
            $out[] = ['categorie' => (string) $row['categorie'], 'famille' => (string) $row['famille'], 'name' => '', 'confidence' => 80];
        }

        return $out;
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
