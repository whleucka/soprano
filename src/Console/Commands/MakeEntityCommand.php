<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Support\Column;
use Hydra\Console\Attributes\AsCommand;
use Hydra\Console\Contracts\OutputInterface;

/**
 * Generates an entity in App\Entities: the shape of one row, and nothing else.
 *
 * Readonly and constructor-promoted, because an entity here is a value and not
 * a record with behaviour — there is no ORM, nothing tracks it, and a setter on
 * one would be a change nothing would ever persist. The types are a first pass
 * over the column types; a nullable column the generator read as required is
 * one line to fix, and it is visible.
 */
#[AsCommand(
    name: 'make:entity',
    description: 'Create an entity in App\\Entities',
)]
final class MakeEntityCommand extends MakeFromTableCommand
{
    /**
     * The key comes last and optional. A create() has no id to pass, so it is
     * null until the row exists; a find() fills it in, so what a read returns
     * can be linked to, edited and deleted by the caller that read it, as the
     * skeleton's own User is.
     */
    private const KEY = 'id';

    protected function nameHint(): string
    {
        return 'The entity name, e.g. "invoice" or "Invoice"';
    }

    protected function suffix(): string
    {
        return '';
    }

    protected function stub(string $class): string
    {
        $properties = [];

        foreach ($this->columns as $column) {
            if ($column->isSecret() || $column->name === self::KEY) {
                continue;
            }

            $properties[] = sprintf(
                '        public %s $%s,',
                $this->type($column),
                $this->camel($column->name),
            );
        }

        foreach ($this->columns as $column) {
            if ($column->name === self::KEY) {
                // An int whatever the column reads as: it is what find(int $id) takes.
                $properties[] = '        public ?int $id = null,';
            }
        }

        $body = implode("\n", $properties);

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace App\\Entities;

        /**
         * One row of {$this->table}.
         *
         * Every property is nullable because the generator cannot see which
         * columns the schema requires. Tighten the ones that are never null —
         * a type that says so is the cheapest check in the application.
         */
        final readonly class {$class}
        {
            public function __construct(
        {$body}
            ) {}
        }

        PHP;
    }

    /**
     * Nullable everything, on purpose. NOT NULL is not visible in what this
     * reads, and a type claiming a column is always present when it is not
     * fails at the one moment it matters — halfway through a write.
     */
    private function type(Column $column): string
    {
        if ($column->isTemporal() || $column->isText()) {
            return '?string';
        }

        return preg_match('/int/i', $column->type) ? '?int' : '?string';
    }

    private function camel(string $column): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $column))));
    }

    protected function afterCreate(OutputInterface $output, string $class): void
    {
        $this->reportSecrets($output);
    }
}
