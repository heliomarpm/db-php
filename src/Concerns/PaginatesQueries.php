<?php

declare(strict_types=1);

namespace HeliomarPM\DbPHP\Concerns;

use HeliomarPM\DbPHP\Results\PaginatedResult;
use HeliomarPM\DbPHP\Results\QueryResult;
use HeliomarPM\DbPHP\Results\SimplePaginatedResult;

trait PaginatesQueries
{
    /**
     * @var array<string, array{countInnerSql: string, hasTopLevelLimit: bool}>
     */
    private static array $paginationSqlCache = [];

    /**
     * Executa uma consulta de leitura.
     *
     * @param array<int|string, mixed> $params
     */
    abstract public function query(string $sql, array $params = []): QueryResult;

    /**
     * Executa consulta paginada retornando registros e metadados de paginação.
     *
     * @param array<int|string, mixed> $params
     */
    public function paginate(string $sql, array $params = [], int $page = 1, int $perPage = 15): PaginatedResult
    {
        $validPage = max(1, $page);
        $validPerPage = max(1, $perPage);
        $offset = ($validPage - 1) * $validPerPage;
        $startNs = hrtime(true);

        $cleanSql = rtrim(trim($sql), ";");
        $countInnerSql = $this->removeTrailingOrderBy($cleanSql);
        $countSql = "SELECT COUNT(*) AS total_count FROM ({$countInnerSql}) AS count_subquery";

        $countResult = $this->query($countSql, $params);
        $total = (int)($countResult->row["total_count"] ?? 0);

        if ($total === 0 || $offset >= $total) {
            return new PaginatedResult(
                items: [],
                total: $total,
                perPage: $validPerPage,
                currentPage: $validPage,
                elapsedTime: (hrtime(true) - $startNs) / 1e9
            );
        }

        [$paginatedSql, $paginatedParams] = $this->buildPaginatedQuery($cleanSql, $params, $validPerPage, $offset);

        $queryResult = $this->query($paginatedSql, $paginatedParams);
        $elapsedTime = (hrtime(true) - $startNs) / 1e9;

        return new PaginatedResult(
            items: $queryResult->rows,
            total: $total,
            perPage: $validPerPage,
            currentPage: $validPage,
            elapsedTime: $elapsedTime
        );
    }

    /**
     * Executa paginação simples em única consulta (LIMIT perPage + 1), sem COUNT(*).
     *
     * @param array<int|string, mixed> $params
     */
    public function simplePaginate(string $sql, array $params = [], int $page = 1, int $perPage = 15): SimplePaginatedResult
    {
        $validPage = max(1, $page);
        $validPerPage = max(1, $perPage);
        $offset = ($validPage - 1) * $validPerPage;
        $startNs = hrtime(true);

        $cleanSql = rtrim(trim($sql), ";");
        [$paginatedSql, $paginatedParams] = $this->buildPaginatedQuery($cleanSql, $params, $validPerPage + 1, $offset);

        $queryResult = $this->query($paginatedSql, $paginatedParams);
        $elapsedTime = (hrtime(true) - $startNs) / 1e9;

        $rows = $queryResult->rows;
        $hasMore = count($rows) > $validPerPage;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $validPerPage);
        }

        return new SimplePaginatedResult(
            items: $rows,
            perPage: $validPerPage,
            currentPage: $validPage,
            hasMorePages: $hasMore,
            elapsedTime: $elapsedTime
        );
    }

    /**
     * Remove a cláusula ORDER BY externa (nível 0) de uma instrução SQL.
     * Preserva ORDER BY presentes dentro de subqueries, window functions, literais ou comentários,
     * bem como cláusulas que contenham placeholders de bind ou LIMIT externo.
     */
    public function removeTrailingOrderBy(string $sql): string
    {
        return $this->analyzePaginationSql($sql)["countInnerSql"];
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array{0: string, 1: array<int|string, mixed>}
     */
    private function buildPaginatedQuery(string $cleanSql, array $params, int $limit, int $offset): array
    {
        $baseSql = $this->hasTopLevelLimit($cleanSql)
            ? "SELECT * FROM ({$cleanSql}) AS paginated_subquery"
            : $cleanSql;

        if (empty($params) || array_is_list($params)) {
            return ["{$baseSql} LIMIT ? OFFSET ?", [...$params, $limit, $offset]];
        }

        $paginatedParams = $params;
        $paginatedParams["__db_limit__"] = $limit;
        $paginatedParams["__db_offset__"] = $offset;

        return ["{$baseSql} LIMIT :__db_limit__ OFFSET :__db_offset__", $paginatedParams];
    }

    private function hasTopLevelLimit(string $sql): bool
    {
        return $this->analyzePaginationSql($sql)["hasTopLevelLimit"];
    }

    /**
     * @return array{countInnerSql: string, hasTopLevelLimit: bool}
     */
    private function analyzePaginationSql(string $sql): array
    {
        if (stripos($sql, "order") === false && stripos($sql, "limit") === false) {
            return ["countInnerSql" => $sql, "hasTopLevelLimit" => false];
        }

        if (isset(self::$paginationSqlCache[$sql])) {
            return self::$paginationSqlCache[$sql];
        }

        $clauses = $this->scanTopLevelClauses($sql);
        $countInnerSql = $sql;

        if ($clauses["orderByPos"] !== null) {
            $trailing = substr($sql, $clauses["orderByPos"]);
            if (!$this->containsPlaceholderOrLimitOutsideLiterals($trailing)) {
                $countInnerSql = rtrim(substr($sql, 0, $clauses["orderByPos"]));
            }
        }

        $analyzed = [
            "countInnerSql" => $countInnerSql,
            "hasTopLevelLimit" => $clauses["hasLimit"],
        ];

        if (count(self::$paginationSqlCache) >= 256) {
            array_shift(self::$paginationSqlCache);
        }
        self::$paginationSqlCache[$sql] = $analyzed;

        return $analyzed;
    }

    /**
     * @return array{orderByPos: ?int, hasLimit: bool}
     */
    private function scanTopLevelClauses(string $sql): array
    {
        $pattern = '/(?:\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`\\\\]|\\\\.|``)*`|(?:--|\#)[^\r\n]*|\/\*[\s\S]*?\*\/)|(\()|(\))|(\bORDER\s+BY\b)|(\bLIMIT\b)/is';

        preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $depth = 0;
        $lastOrderByPos = null;
        $hasLimit = false;

        foreach ($matches as $m) {
            if (isset($m[1]) && $m[1][1] !== -1) {
                $depth++;
            } elseif (isset($m[2]) && $m[2][1] !== -1) {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && isset($m[3]) && $m[3][1] !== -1) {
                $lastOrderByPos = (int)$m[3][1];
            } elseif ($depth === 0 && isset($m[4]) && $m[4][1] !== -1) {
                $hasLimit = true;
            }
        }

        return ["orderByPos" => $lastOrderByPos, "hasLimit" => $hasLimit];
    }

    private function containsPlaceholderOrLimitOutsideLiterals(string $sqlFragment): bool
    {
        $stripped = (string)preg_replace(
            "/('(?:[^'\\\\]|\\\\.|'')*'|\"(?:[^\"\\\\]|\\\\.|\"\")*\"|`(?:[^`\\\\]|\\\\.|``)*`|(?:--|#)[^\\r\\n]*|\\/\\*[\\s\\S]*?\\*\\/)/",
            " ",
            $sqlFragment
        );

        return str_contains($stripped, "?")
            || preg_match("/(?<!:):[a-zA-Z_][a-zA-Z0-9_]*/", $stripped) === 1
            || preg_match('/\bLIMIT\b/i', $stripped) === 1;
    }
}
