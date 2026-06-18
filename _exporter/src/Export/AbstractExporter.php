<?php
/**
 * AbstractExporter — shared keyset pagination for chunked exporters.
 *
 * A subclass defines: baseSelect() (SELECT ... FROM ... [JOIN ...]),
 * keyExpression() (e.g. "u.user_id") and keyColumn() (alias in the result),
 * plus transform()/total(). This base builds WHERE key > ? ORDER BY key LIMIT ?.
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Database;

abstract class AbstractExporter implements ExporterInterface
{
    protected Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /** SQL prefix: "SELECT ... FROM xf_... [JOIN ...]" without WHERE/ORDER/LIMIT. */
    abstract protected function baseSelect(): string;

    /** SQL key expression for WHERE/ORDER (e.g. "u.user_id"). */
    abstract protected function keyExpression(): string;

    /** Name of the key column in the result (e.g. "user_id"). */
    abstract protected function keyColumn(): string;

    public function fetchRows(int $afterKey, int $limit): array
    {
        $key = $this->keyExpression();
        $sql = $this->baseSelect()
            . ' WHERE ' . $key . ' > :afterKey'
            . ' ORDER BY ' . $key . ' ASC'
            . ' LIMIT :lim';

        $stmt = $this->db->prepareRead($sql);
        $stmt->bindValue(':afterKey', $afterKey, \PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function keyOf(array $row): int
    {
        return (int) $row[$this->keyColumn()];
    }

    // Default no-op hooks; subclasses override as needed.
    public function afterBatch(): void
    {
    }

    public function finalize(): void
    {
    }
}
