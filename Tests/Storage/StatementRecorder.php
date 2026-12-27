<?php

declare(strict_types=1);

namespace Tests\Storage;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * A DBAL driver middleware that records each prepared statement as it is executed: its SQL and the
 * values bound to its positional placeholders, in order. For tests that EXPLAIN the statements a
 * store sends.
 */
final class StatementRecorder implements Middleware
{
    /** @var list<array{sql: string, params: list<mixed>}> */
    public array $statements = [];

    /**
     * The last recorded statement whose SQL matches the regular expression.
     *
     * @return array{sql: string, params: list<mixed>} The statement and its values.
     */
    public function last(string $pattern): array
    {
        foreach (array_reverse($this->statements) as $statement) {
            if (preg_match($pattern, $statement['sql']) === 1) {
                return $statement;
            }
        }

        throw new \LogicException('No statement matching ' . $pattern . ' was recorded.');
    }

    /**
     * Records one executed statement.
     *
     * @param string      $sql    The statement's SQL.
     * @param list<mixed> $params The values bound to its positional placeholders, in order.
     */
    public function record(string $sql, array $params): void
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params];
    }

    /** Wraps the driver so that every statement run through it is recorded. */
    public function wrap(Driver $driver): Driver
    {
        $recorder = $this;

        return new class ($driver, $recorder) extends AbstractDriverMiddleware {
            /** Wraps the driver with the recorder. */
            public function __construct(Driver $driver, private readonly StatementRecorder $recorder)
            {
                parent::__construct($driver);
            }

            /** Wraps each connection the driver opens so its statements are recorded. */
            public function connect(#[\SensitiveParameter] array $params): DriverConnection
            {
                return new class (parent::connect($params), $this->recorder) extends AbstractConnectionMiddleware {
                    /** Wraps a connection with the recorder. */
                    public function __construct(DriverConnection $connection, private readonly StatementRecorder $recorder)
                    {
                        parent::__construct($connection);
                    }

                    /** Wraps the prepared statement so its execution is recorded. */
                    public function prepare(string $sql): Statement
                    {
                        return new class (parent::prepare($sql), $sql, $this->recorder) extends AbstractStatementMiddleware {
                            /** @var array<int, mixed> */
                            private array $params = [];

                            /** Wraps a prepared statement with its SQL and the recorder. */
                            public function __construct(Statement $statement, private readonly string $sql, private readonly StatementRecorder $recorder)
                            {
                                parent::__construct($statement);
                            }

                            /** Remembers the value bound to a placeholder, then binds it. */
                            public function bindValue(int|string $param, mixed $value, ParameterType $type): void
                            {
                                $this->params[(int) $param] = $value;
                                parent::bindValue($param, $value, $type);
                            }

                            /** Records the SQL and the bound values in order, then runs the statement. */
                            public function execute(): Result
                            {
                                ksort($this->params);
                                $this->recorder->record($this->sql, array_values($this->params));

                                return parent::execute();
                            }
                        };
                    }

                    /** Records the SQL of a statement run without being prepared, with no values. */
                    public function query(string $sql): Result
                    {
                        $this->recorder->record($sql, []);

                        return parent::query($sql);
                    }
                };
            }
        };
    }
}
