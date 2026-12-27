<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le serveur n'a pas de console : la reprise des données se fait pendant le déploiement, avec les migrations.
 * La base SQLite est seulement lue. Au moindre écart, rien n'est gardé dans MySQL et le site n'est pas remplacé.
 */
final class Version20261227110100 extends AbstractMigration
{
    /**
     * Dans l'ordre des clés étrangères. messenger_messages n'est pas utilisée.
     */
    private const TABLES = [
        'access_group' => ['id', 'name', 'position', 'image'],
        'user' => ['id', 'email', 'roles', 'password', 'fullname', 'last_login_at', 'preferred_view_mode', 'avatar_filename', 'access_group_id'],
        'parent_directory' => ['id', 'name', 'is_public', 'owner_role_id', 'user_created_id'],
        'parent_directory_permission' => ['id', 'read', 'write', 'role_id', 'parent_directory_id'],
        'user_actions' => ['id', 'action_type', 'description', 'target_path', 'old_value', 'new_value', 'metadata', 'created_at', 'user_id'],
        'reset_password_request' => ['id', 'selector', 'hashed_token', 'requested_at', 'expires_at', 'user_id'],
    ];

    private const JSON_COLUMNS = ['roles', 'metadata'];

    /** Dernière migration de Kumora sur SQLite, version 1.3.1 */
    private const LAST_SQLITE_MIGRATION = 'DoctrineMigrations\Version20261227023000';

    /** @var array<string, list<array<string, float|int|string|null>>> */
    private array $source = [];

    public function getDescription(): string
    {
        return 'Reprise des données de la base SQLite kumora.db, si elle existe';
    }

    public function up(Schema $schema): void
    {
        $dataDir = str_replace('%kernel.project_dir%', dirname(__DIR__), (string) ($_SERVER['DATA_DIR'] ?? $_ENV['DATA_DIR'] ?? ''));
        $this->abortIf('' === $dataDir || str_contains($dataDir, '%'), 'DATA_DIR est absent ou illisible.');

        $file = $dataDir . '/kumora.db';
        if (!is_file($file)) {
            // Sans ce contrôle, un mauvais DATA_DIR mettrait en ligne un site vide
            $this->abortIf([] !== (glob($dataDir . '/uploads/*') ?: []), 'Des fichiers sont présents, mais pas la base kumora.db.');
            $this->write('Pas de base SQLite : rien à reprendre.');

            return;
        }

        foreach (array_keys(self::TABLES) as $table) {
            $this->abortIf(0 !== (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM `%s`', $table)), sprintf('La table %s contient déjà des données.', $table));
        }

        $this->source = $this->readSource($file);

        foreach (self::TABLES as $table => $columns) {
            $sql = sprintf('INSERT INTO `%s` (`%s`) VALUES (%s)', $table, implode('`, `', $columns), implode(', ', array_fill(0, count($columns), '?')));
            foreach ($this->source[$table] as $row) {
                $this->addSql($sql, array_values($row));
            }
        }
    }

    /**
     * Relit tout avant la validation de la transaction : selon son réglage, MySQL peut couper une valeur sans erreur.
     */
    public function postUp(Schema $schema): void
    {
        foreach ($this->source as $table => $rows) {
            $copied = $this->connection->fetchAllAssociative(sprintf('SELECT `%s` FROM `%s` ORDER BY id', implode('`, `', self::TABLES[$table]), $table));
            if (count($copied) !== count($rows)) {
                throw new \RuntimeException(sprintf('Table %s : %d lignes reprises sur %d.', $table, count($copied), count($rows)));
            }

            foreach ($rows as $index => $row) {
                if ($this->normalize($row) !== $this->normalize($copied[$index])) {
                    throw new \RuntimeException(sprintf('Table %s : la ligne %s diffère de l\'original.', $table, $row['id']));
                }
            }

            // Le journal de la CI est public : uniquement des nombres
            $this->write(sprintf('%s : %d lignes reprises et vérifiées.', $table, count($rows)));
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }

    /**
     * @return array<string, list<array<string, float|int|string|null>>>
     */
    private function readSource(string $file): array
    {
        $sqlite = new \SQLite3($file, SQLITE3_OPEN_READONLY);
        $sqlite->enableExceptions(true);
        $sqlite->busyTimeout(10000);
        // Une seule lecture cohérente pour toutes les tables
        $sqlite->exec('BEGIN');

        $isUpToDate = 1 === $sqlite->querySingle(sprintf("SELECT COUNT(*) FROM doctrine_migration_versions WHERE version = '%s'", self::LAST_SQLITE_MIGRATION));
        $this->abortIf(!$isUpToDate, 'La base SQLite n\'est pas à jour : passer d\'abord par la version 1.4.0.');

        $source = [];
        foreach (self::TABLES as $table => $columns) {
            $source[$table] = [];
            $result = $sqlite->query(sprintf('SELECT "%s" FROM "%s" ORDER BY id', implode('", "', $columns), $table));
            while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
                $source[$table][] = $row;
            }
        }

        $sqlite->close();

        return $source;
    }

    /**
     * MySQL réordonne les clés des objets JSON, et les types des nombres varient d'une base à l'autre.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, string|null>
     */
    private function normalize(array $row): array
    {
        foreach ($row as $column => $value) {
            if (null !== $value && in_array($column, self::JSON_COLUMNS, true)) {
                $value = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($value)) {
                    $this->sortKeys($value);
                }

                $value = json_encode($value, JSON_THROW_ON_ERROR);
            }

            $row[$column] = null === $value ? null : (string) $value;
        }

        return $row;
    }

    /**
     * @param array<mixed> $value
     */
    private function sortKeys(array &$value): void
    {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $this->sortKeys($item);
            }
        }

        unset($item);

        if (!array_is_list($value)) {
            ksort($value);
        }
    }
}
