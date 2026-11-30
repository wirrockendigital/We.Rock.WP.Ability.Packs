<?php
/** Exercise preview-placeholder protection against raw native rows and normalized model doubles. */
declare(strict_types=1);
namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    define('ABSPATH', __DIR__ . '/');
    define('ARRAY_A', 'ARRAY_A');
    define('DB_NAME', 'fixture');
    define('CODE_SNIPPETS_VERSION', $argv[1] ?? '4.1.1');

    /** Keep failures independent of a live WordPress installation. */
    class WP_Error {
        public function __construct(public string $code, public string $message, public array $data = []) {}
    }
    function is_multisite(): bool { return false; }
    function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }

    /** Preserve raw database status independently of the normalized snippet model. */
    final class Database {
        public array $row = [];
        public string $last_error = '';
        public int $nativeWrites = 0;
        public string $statusFailure = '';
        public function prepare(string $sql, mixed ...$args): string { return vsprintf($sql, $args); }
        public function get_var(string $sql): mixed {
            if (str_contains($sql, 'SELECT ENGINE')) return 'InnoDB';
            if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return 1;
            if (str_contains($sql, 'SELECT active')) {
                if ($this->statusFailure === 'error') $this->last_error = 'Fixture read failure';
                return $this->statusFailure === 'missing' ? null : $this->row['active'];
            }
            throw new \RuntimeException('Unexpected database read.');
        }
        public function get_row(string $sql, string $format): array { return $this->row; }
        public function query(string $sql): int { return 1; }
    }
    $GLOBALS['wpdb'] = new Database();
}
namespace Code_Snippets\Model {
    /** Model the reviewed boolean normalization without exposing the newer draft property. */
    class Snippet {
        public int $id;
        public string $name;
        public string $scope;
        public int $priority;
        public bool $active;
        public bool $trashed;
        public bool $locked = false;
        public int $cloud_id = 0;
        public int $condition_id = 0;
        public array $tags = [];
        public string $code = '';
        public string $desc = '';
        public function __construct(array $row = []) {
            $this->id = $row['id'] ?? 0;
            $this->name = $row['name'] ?? 'Fixture';
            $this->scope = $row['scope'] ?? 'site-css';
            $this->priority = $row['priority'] ?? 10;
            $this->active = ($row['active'] ?? 0) === 1;
            $this->trashed = ($row['active'] ?? 0) === -1;
            $this->locked = $row['locked'] ?? false;
            $this->cloud_id = $row['cloud_id'] ?? 0;
            $this->condition_id = $row['condition_id'] ?? 0;
        }
    }
    /** Newer native models additionally identify placeholders through their draft property. */
    final class PreviewAwareSnippet extends Snippet {
        public bool $draft;
        public function __construct(array $row = []) {
            parent::__construct($row);
            $this->draft = ($row['active'] ?? 0) === -2;
        }
    }
}
namespace Code_Snippets {
    use Code_Snippets\Model\Snippet;
    /** Expose only the native contracts consumed by the pack. */
    function code_snippets(): object {
        return new class {
            public object $db;
            public function __construct() {
                $this->db = new class {
                    public function get_table_name(bool $network): string { return 'wp_snippets'; }
                };
            }
            public function current_user_can(): bool { return true; }
        };
    }
    function clean_snippets_cache(string $table): void {}
    function is_snippet_locked(int $id, bool $network): bool { return $GLOBALS['wpdb']->row['locked'] ?? false; }
    function get_snippet(int $id, bool $network): Snippet {
        return CODE_SNIPPETS_VERSION === '4.1.1'
            ? new \Code_Snippets\Model\PreviewAwareSnippet($GLOBALS['wpdb']->row)
            : new Snippet($GLOBALS['wpdb']->row);
    }
    function get_snippets(array $ids, bool $network): array { return [get_snippet(1, false)]; }

    /** Count native writes so a successful guard cannot conceal a writer invocation. */
    function save_snippet(Snippet $snippet): Snippet {
        $db = $GLOBALS['wpdb'];
        $db->nativeWrites++;
        $db->row['active'] = (int)$snippet->active;
        $db->row['name'] = $snippet->name;
        return get_snippet($snippet->id, false);
    }
    function activate_snippet(int $id, bool $network): Snippet {
        $GLOBALS['wpdb']->nativeWrites++;
        $GLOBALS['wpdb']->row['active'] = 1;
        return get_snippet($id, false);
    }
    function deactivate_snippet(int $id, bool $network): Snippet {
        $GLOBALS['wpdb']->nativeWrites++;
        $GLOBALS['wpdb']->row['active'] = 0;
        return get_snippet($id, false);
    }
    function trash_snippet(int $id, bool $network): bool {
        $GLOBALS['wpdb']->nativeWrites++;
        $GLOBALS['wpdb']->row['active'] = -1;
        return true;
    }
    function restore_snippet(int $id, bool $network): bool {
        $GLOBALS['wpdb']->nativeWrites++;
        $GLOBALS['wpdb']->row['active'] = 0;
        return true;
    }
}
namespace {
    require dirname(__DIR__) . '/src/Adapter.php';
    use WeRock\CodeSnippetsAbilities\Adapter;

    /** Fail with a bounded label instead of dumping fixture contents. */
    function check(bool $condition, string $label): void {
        if (!$condition) throw new \RuntimeException($label);
    }
    /** Build fresh arguments through the public metadata/revision path. */
    function arguments(string $operation, bool $dryRun): array {
        $args = ['id'=>1, 'expected_revision'=>Adapter::run('get-snippet', ['id'=>1])['revision'],
            'reason'=>'Preview placeholder regression', 'dry_run'=>$dryRun];
        if ($operation === 'update-snippet') $args['changes'] = ['name'=>'Updated fixture'];
        if ($operation === 'activate-snippet') $args['acknowledge_execution'] = true;
        return $args;
    }

    $db = $GLOBALS['wpdb'];
    $operations = ['update-snippet', 'activate-snippet', 'deactivate-snippet', 'trash-snippet', 'restore-snippet'];
    foreach ($operations as $operation) {
        foreach ([true, false] as $dryRun) {
            $db->row = ['id'=>1, 'active'=>-2, 'name'=>'Native preview fixture'];
            $before = $db->row;
            $read = Adapter::run('get-snippet', ['id'=>1]);
            check($read['draft'] && !$read['active'] && !$read['trashed'], 'Draft metadata lost.');
            check(Adapter::listing([])['items'][0]['draft'], 'Catalog draft metadata lost.');
            $result = Adapter::run($operation, arguments($operation, $dryRun));
            check($result instanceof WP_Error && $result->code === 'wrd_code_snippets_protected', 'Draft mutation was allowed: ' . $operation);
            check($db->row === $before && $db->nativeWrites === 0, 'Draft reached native writer.');
        }
    }

    // Ordinary lifecycle operations remain available with the same fresh revisions.
    foreach ($operations as $operation) {
        foreach ([true, false] as $dryRun) {
            $status = $operation === 'restore-snippet' ? -1 : ($operation === 'deactivate-snippet' ? 1 : 0);
            $db->row = ['id'=>1, 'active'=>$status, 'name'=>'Saved fixture'];
            $before = $db->row;
            $writes = $db->nativeWrites;
            check(!Adapter::run('get-snippet', ['id'=>1])['draft'], 'Saved snippet incorrectly marked draft.');
            $result = Adapter::run($operation, arguments($operation, $dryRun));
            check(is_array($result) && $result['dry_run'] === $dryRun, 'Saved lifecycle blocked: ' . $operation);
            check($db->nativeWrites === $writes + ($dryRun ? 0 : 1), 'Unexpected native lifecycle write count.');
            if ($dryRun) check($db->row === $before, 'Preview changed a saved row.');
            else check($db->row['active'] === match ($operation) {
                'activate-snippet'=>1, 'trash-snippet'=>-1, default=>0,
            }, 'Native lifecycle state was not preserved.');
        }
    }

    // Existing protected classes and stale-revision rejection remain effective.
    foreach (['locked'=>true, 'cloud_id'=>4, 'condition_id'=>9, 'scope'=>'single-use'] as $field=>$value) {
        $db->row = ['id'=>1, 'active'=>0, 'name'=>'Protected fixture', $field=>$value];
        $writes = $db->nativeWrites;
        $result = Adapter::run('update-snippet', arguments('update-snippet', false));
        check($result instanceof WP_Error && $result->code === 'wrd_code_snippets_protected', 'Existing protection lost.');
        check($db->nativeWrites === $writes, 'Protected row reached writer.');
    }
    $db->row = ['id'=>1, 'active'=>0, 'name'=>'Saved fixture'];
    $args = arguments('update-snippet', false);
    $args['expected_revision'] = str_repeat('0', 64);
    $result = Adapter::run('update-snippet', $args);
    check($result instanceof WP_Error && $result->code === 'wrd_code_snippets_revision', 'Stale revision accepted.');

    // A missing/erroring status read fails closed rather than casting null to inactive.
    foreach (['missing', 'error'] as $failure) {
        $args = arguments('update-snippet', false);
        $writes = $db->nativeWrites;
        $db->statusFailure = $failure;
        $blocked = false;
        try { Adapter::run('update-snippet', $args); }
        catch (\RuntimeException $error) { $blocked = true; }
        check($blocked && $db->nativeWrites === $writes, 'Unreadable status reached native writer.');
        $db->statusFailure = '';
        $db->last_error = '';
    }
    echo 'PASS: ' . CODE_SNIPPETS_VERSION . ' draft reads; 10 blocked draft mutations; 10 saved lifecycle paths; existing protections; status failures' . "\n";
}
