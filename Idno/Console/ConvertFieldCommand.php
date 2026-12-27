<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Common\Entity;
use Idno\Identity\RecordResolver;
use Idno\Identity\ReferenceFieldConverter;
use Idno\Identity\ResolvedRecord;
use Idno\Storage\Criteria;
use Idno\Storage\JsonRecordStore;
use Idno\Storage\RecordStore;
use Idno\Upgrade\References\ReferenceFields;
use Idno\Upgrade\References\ReferenceMap;
use Idno\Upgrade\References\UnresolvedReferences;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * `idno:identifiers:convert-field <class> <field> [--refers-to=member] [--keys] [--dry-run]`: turns the references one plugin stored in one field of its own
 * records into record ids, as the upgrade did for the core's and the bundled plugins' fields.
 *
 * The field holds one value, a list of values, or (`--keys`) a map whose keys are the references. A value is converted when it is a public id the site
 * published (a record's `getUUID()` of the 1.x releases), or an address of a record on one of the site's addresses (the current one, and `previous_addresses`),
 * and the record it names is of the kind `--refers-to` says (`member`, the default; `member-or-group`; `post`, any record that is neither; `any`: a record of the
 * entity store). A value that is already the id of a record of that kind stays and is counted, so a second run changes nothing. A value that names no record, one of
 * another kind, another site's address, a stored file, or one that is not text is left as it is and listed (control characters replaced, the length bounded, at most
 * LISTED of them), and does not fail the run.
 *
 * It reads the records of the class (exactly that class, not its subclasses) BATCH at a time, newest first, and writes each record whose field changed straight to
 * the record store, as the upgrade does: no `canEdit()`, no events, the record's `updated` time kept. Each record is written whole and on its own, so an interrupted run
 * leaves every record either converted or untouched and a second run goes on; a record that changed between its read and its write is left (and said) rather than
 * overwritten. `--dry-run` reads and counts and writes nothing.
 *
 * Exit codes: 0 when the run finished (whether or not values were left), 1 when a record could not be written or changed meanwhile (run it again) and when the
 * legacy application is not there, 2 for an argument it refuses.
 *
 * It refuses the fields of every record (`owner`, `access`, `uuid`, `_id`, ...) and the fields the upgrade converts (`ReferenceFields`): those are the site's.
 *
 * Example, to see what would change in a plugin's `reply_to` field before changing it:
 *
 *     composer console -- idno:identifiers:convert-field "IdnoPlugins\Example\Note" reply_to --refers-to=post --dry-run
 */
#[AsCommand(name: 'idno:identifiers:convert-field', description: 'Converts the references a plugin stored in one field of its records to record ids')]
final class ConvertFieldCommand extends Command
{
    /** The records read and held in memory at a time. */
    public const BATCH = 200;

    /** The values left as they are that are printed one by one; the rest are counted. */
    public const LISTED = 50;

    /** The most values (and ids) remembered for the run: the answers of a member named by every record come back at once. */
    private const ANSWERS = 5000;

    /** The longest value looked up, in bytes: an address is at most 2048 bytes anywhere. */
    private const LONGEST = 2048;

    /** The fields every record has, or that the site decides: none of them is a plugin's own reference. */
    private const RESERVED = ['_id', 'uuid', 'owner', 'access', 'entity_subtype', 'siteid', 'created', 'updated'];

    /** What `--refers-to` says, and the kind of record the upgrade calls it. */
    private const KINDS = [
        'member' => ReferenceFields::USER,
        'member-or-group' => ReferenceFields::USER_OR_GROUP,
        'post' => ReferenceFields::POST,
        'any' => ReferenceFields::ANY,
    ];

    /** @var array<string, array{0: string, 1: ?string, 2: string}> what a value names, by the value */
    private array $answers = [];

    /**
     * @param \Closure(): RecordStore $store the record store the field values are read from and saved to, built when first needed
     * @param \Closure(): RecordResolver $resolver what turns an address into the record it names, built when first needed
     * @param \Closure(): \Doctrine\DBAL\Connection $connection the site's database, to keep the `created` column of a record whose document has no `created`
     */
    public function __construct(
        #[AutowireServiceClosure(RecordStore::class)]
        private readonly \Closure $store,
        #[AutowireServiceClosure(RecordResolver::class)]
        private readonly \Closure $resolver,
        #[AutowireServiceClosure('database_connection')]
        private readonly \Closure $connection,
    )
    {
        parent::__construct();
    }

    /** Declares the two arguments, the options and the help text described on the class. */
    protected function configure(): void
    {
        $this
            ->addArgument('class', InputArgument::REQUIRED, 'The full name of your entity class, as stored (for example "IdnoPlugins\\Example\\Note"); its plugin must be on')
            ->addArgument('field', InputArgument::REQUIRED, 'The field of the records that holds the references')
            ->addOption('refers-to', null, InputOption::VALUE_REQUIRED, 'What the references name: member (the default), member-or-group, post (a record that is neither) or any', 'member')
            ->addOption('keys', null, InputOption::VALUE_NONE, 'The field is a map whose keys are the references (its values stay with them)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Say what would be converted and change nothing')
            ->setHelp(
                "Run it once for each field of your plugin that holds the published id (what getUUID gave) or the address of a member or a post.\n"
                . "It is safe to run again: a value that is already an id is left, so a second run changes nothing.\n\n"
                . "  idno:identifiers:convert-field \"IdnoPlugins\\Example\\Note\" favourite_member --dry-run\n"
                . "  idno:identifiers:convert-field \"IdnoPlugins\\Example\\Note\" reply_to --refers-to=post\n"
                . "  idno:identifiers:convert-field \"IdnoPlugins\\Example\\Circle\" followers --keys",
            );
    }

    /** Validates the arguments, then walks the class's records a batch at a time, converting and reporting as described on the class. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $class = ltrim(trim((string) $input->getArgument('class')), '\\');
        $field = (string) $input->getArgument('field');
        $refersTo = (string) $input->getOption('refers-to');
        $dryRun = (bool) $input->getOption('dry-run');

        $refusal = $this->refusal($class, $field, $refersTo);
        if ($refusal !== null) {
            $error->writeln('<error>' . OutputFormatter::escape($refusal) . '</error>');

            return Command::INVALID;
        }

        $this->answers = [];
        $store = ($this->store)();
        $resolver = ($this->resolver)();
        $kind = self::KINDS[$refersTo];
        $converter = new ReferenceFieldConverter(fn (string $value): array => $this->classify($value, $kind, $store, $resolver), (bool) $input->getOption('keys'));
        $criteria = Criteria::fromLegacyArray(['entity_subtype' => $class]);

        $looked = 0;
        $holding = 0;
        $recordsChanged = 0;
        $converted = 0;
        $already = 0;
        $left = 0;
        $failed = 0;
        $meanwhile = 0;
        $listed = [];
        $offset = 0;
        do {
            $batch = $store->find('entities', $criteria, self::BATCH, $offset);
            foreach ($batch as $record) {
                ++$looked;
                $id = $record['_id'] ?? null;
                if (!is_string($id) || $id === '' || !array_key_exists($field, $record) || $record[$field] === null) {
                    continue;
                }
                ++$holding;
                $result = $converter->convert($record[$field]);
                if ($result['converted'] > 0 && !$dryRun) {
                    $outcome = $this->write($store, $id, $field, $record[$field], $result['value']);
                    if ($outcome !== true) {
                        // Nothing of this record is counted: it was not converted
                        $outcome === null ? ++$meanwhile : ++$failed;
                        continue;
                    }
                }
                $already += $result['already'];
                $left += count($result['left']);
                foreach ($result['left'] as $item) {
                    if (count($listed) < self::LISTED) {
                        $listed[] = [$id, $item['value'], $item['reason']];
                    }
                }
                if ($result['converted'] > 0) {
                    ++$recordsChanged;
                    $converted += $result['converted'];
                }
            }
            // A row whose document cannot be read is not in the page, so the page is counted in rows asked for, and the run ends on an empty page
            $offset += self::BATCH;
            if ($output->isVerbose()) {
                $output->writeln('Looked at ' . $looked . ' records so far.');
            }
        } while ($batch !== []);

        $output->writeln(($dryRun ? 'Dry run: nothing was changed. ' : '') . 'Field "' . $field . '" of ' . $class . ' (references to: ' . $refersTo . ')', OutputInterface::OUTPUT_PLAIN);
        $output->writeln('Records looked at: ' . $looked);
        if ($looked === 0) {
            $output->writeln('No record of the class ' . $class . ' was found: only records of exactly that class are read, not those of its subclasses.', OutputInterface::OUTPUT_PLAIN);
        }
        $output->writeln('Records holding the field: ' . $holding);
        $output->writeln(($dryRun ? 'Values that would be converted to ids: ' : 'Values converted to ids: ') . $converted . ' (in ' . $recordsChanged . ' records)');
        $output->writeln('Values that are ids already: ' . $already);
        $output->writeln('Values left as they are: ' . $left);
        foreach ($listed as [$id, $value, $reason]) {
            $output->writeln('  record ' . UnresolvedReferences::printable($id, 64) . ': ' . UnresolvedReferences::printable($value, 200) . ' ' . UnresolvedReferences::printable($reason, 200), OutputInterface::OUTPUT_PLAIN);
        }
        if ($left > count($listed)) {
            $output->writeln('  and ' . ($left - count($listed)) . ' more');
        }
        if ($failed > 0) {
            $error->writeln('<error>' . $failed . ' records could not be written and were left as they were. Run the command again.</error>');
        }
        if ($meanwhile > 0) {
            $error->writeln('<error>' . $meanwhile . ' records changed while the command ran and were left as they were. Run the command again.</error>');
        }

        return $failed > 0 || $meanwhile > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Why the arguments are refused, or null.
     */
    private function refusal(string $class, string $field, string $refersTo): ?string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $class) !== 1 || !class_exists($class) || !is_subclass_of($class, Entity::class) || (new \ReflectionClass($class))->isAbstract()) {
            return 'The class "' . UnresolvedReferences::printable($class, 200) . '" is not an entity class of this site. Give its full name, and turn its plugin on so that it loads.';
        }
        if (str_starts_with($class, 'Idno\\Entities\\') || str_starts_with($class, 'Idno\\Core\\')) {
            return 'The class "' . $class . '" is one of Idno\'s own records (members, groups, files, settings): its references are converted by the upgrade, and this command would print what its fields hold. It is for the entity classes of your own plugin.';
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,99}$/', $field) !== 1) {
            return 'The field "' . UnresolvedReferences::printable($field, 100) . '" is not a field name: it is letters, digits, "_" and "-", and starts with a letter or "_".';
        }
        if (in_array($field, self::RESERVED, true)) {
            return 'The field "' . $field . '" is part of every record, and is not yours to convert here: the upgrade converts owner and access, and uuid and _id are the record\'s own.';
        }
        foreach (ReferenceFields::forClass($class) as $entry) {
            if ($entry['field'] === $field) {
                return 'The field "' . $field . '" of ' . $class . ' is converted by the upgrade: this command is for the fields your own plugin added.';
            }
        }
        if (!isset(self::KINDS[$refersTo])) {
            return 'The value "' . UnresolvedReferences::printable($refersTo, 50) . '" of --refers-to is not one of member, member-or-group, post, any.';
        }

        return null;
    }

    /**
     * Writes the field of a record, as it was when it was read and so as it is now, and checks it reads back. True when written; null when the record had
     * changed since (nothing is written); false when the store refused it or it did not read back.
     */
    private function write(RecordStore $store, string $id, string $field, mixed $before, mixed $after): ?bool
    {
        $current = $store->findById('entities', $id);
        if ($current === null || ($current[$field] ?? null) !== $before) {
            return null;
        }
        $current[$field] = $after;
        // A record whose document has no `created` is saved with the time of the save: its column is put back as it was (as the MongoDB import's conversion does)
        $table = JsonRecordStore::tableName('entities');
        $connection = ($this->connection)();
        $created = empty($current['created']) && $table !== null ? $connection->fetchOne('select created from ' . $table . ' where id = ?', [$id]) : false;
        if ($store->save('entities', $current) !== $id) {
            return false;
        }
        if ($created !== false) {
            $connection->executeStatement('update ' . $table . ' set created = ? where id = ? and created <> ?', [(string) $created, $id, (string) $created]);
        }
        $stored = $store->findById('entities', $id);

        return $stored !== null && json_encode($stored[$field] ?? null) === json_encode($after);
    }

    /**
     * What a value names, of the right kind: ALREADY (it is that record's id), CONVERTED (it is its public id, or an address of it), or LEFT with the reason.
     *
     * @return array{0: string, 1: ?string, 2: string} the outcome constant, the record id to store (null when the value is left), and why it is left (empty otherwise)
     */
    private function classify(string $value, string $kind, RecordStore $store, RecordResolver $resolver): array
    {
        if (isset($this->answers[$value])) {
            return $this->answers[$value];
        }
        if (count($this->answers) >= self::ANSWERS) {
            $this->answers = [];
        }

        return $this->answers[$value] = $this->ask($value, $kind, $store, $resolver);
    }

    /**
     * Looks the value up as a public id, a record id or an address, without the memo `classify()` keeps.
     *
     * @return array{0: string, 1: ?string, 2: string} the outcome constant, the record id to store (null when the value is left), and why it is left (empty otherwise)
     */
    private function ask(string $value, string $kind, RecordStore $store, RecordResolver $resolver): array
    {
        if (strlen($value) > self::LONGEST || !mb_check_encoding($value, 'UTF-8')) {
            return [ReferenceFieldConverter::LEFT, null, 'is not the id or the address of a record'];
        }
        // Exactly the record's public id, else exactly its id (the store's column may ignore capitals or trailing spaces: the bytes decide)
        $record = $store->findByUuid('entities', $value);
        $already = false;
        if ($record === null || ($record['uuid'] ?? null) !== $value) {
            $record = $store->findById('entities', $value);
            $already = $record !== null;
            if ($record !== null && ($record['_id'] ?? null) !== $value) {
                $record = null;
            }
        }
        if ($record === null) {
            $named = $resolver->resolve($value);
            if ($named !== null && $named->kind === ResolvedRecord::FILE) {
                return [ReferenceFieldConverter::LEFT, null, 'is the address of a stored file'];
            }
            $record = $named !== null ? $store->findById('entities', $named->id) : null;
            $already = false;
        }
        if ($record === null || !is_string($record['_id'] ?? null) || $record['_id'] === '') {
            return [ReferenceFieldConverter::LEFT, null, 'names no record of this site'];
        }
        $id = $record['_id'];
        $class = is_string($record['entity_subtype'] ?? null) ? $record['entity_subtype'] : '';
        if (ReferenceMap::of([$value => ['id' => $id, 'type' => $class]])->idOf($value, $kind) === null) {
            return [ReferenceFieldConverter::LEFT, null, 'names a record that is not of the kind the field refers to (' . UnresolvedReferences::printable($class, 100) . ')'];
        }

        return [$already ? ReferenceFieldConverter::ALREADY : ReferenceFieldConverter::CONVERTED, $id, ''];
    }
}
