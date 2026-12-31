<?php

namespace Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/**
 * Reads PHP code and finds the queries on tables that hold an organization's
 * or a person's rows (App\Models, DB::table and raw SQL) that aren't plainly
 * limited to one of them. UnlimitedQueryScanTest says which of those are
 * right, and why.
 *
 * Plainly limited means one step of the query itself is one of:
 * - where('employer_id', …) or whereIn, on a column that names an owner or a
 *   parent record (LIMITS), with "=" and a value that isn't read straight
 *   from the request;
 * - whereKey($record->id) or find($record->x_id): a record already in hand;
 * - a scope that takes the owner (SCOPES);
 * and no later step is an orWhere, which would open it again.
 *
 * Everything else counts as unlimited, a when() included: with nothing to
 * limit by, it reads every row. It looks at one query at a time and doesn't
 * run anything, so it can't tell whether the owner is the right one: the
 * TenantIsolation tests do that. Two things are left to those tests on
 * purpose: a query through a relation ($employer->employees()), which is
 * limited by the record it starts from, and a record the route itself loads
 * from the address.
 */
final class OrganizationQueryScanner
{
    private const LIMITS = ['employer_id', 'employee_id', 'merchant_id', 'district_id', 'organization_id', 'user_id',
        'redemption_id', 'correction_id', 'credit_purchase_id', 'merchant_payout_id', 'merchant_application_id', 'employer_application_id',
        'partnership_id', 'stripe_change_id', 'reversed_payout_id'];

    private const SCOPES = ['inDistrict', 'forDistrict', 'matching', 'redeemableFor'];

    /** A chain with one of these adds or builds a row, or listens for one; it reads nothing. */
    private const NOT_A_READ = ['create', 'forceCreate', 'forceFill', 'make', 'insert', 'insertGetId', 'insertOrIgnore', 'factory', 'creating', 'created', 'updating', 'updated', 'saving',
        'saved', 'deleting', 'deleted', 'observe', 'withoutEvents', 'unguarded', 'preventLazyLoading', 'class', 'getTable'];

    private const RAW = ['select', 'selectOne', 'scalar', 'cursor', 'statement', 'unprepared', 'insert', 'update', 'delete', 'affectingStatement', 'selectResultSets'];

    private const FROM_THE_REQUEST = ['input', 'get', 'query', 'post', 'integer', 'string', 'str', 'validated', 'validate', 'route', 'json', 'all', 'only', 'cookie', 'header'];

    private const DB = 'Illuminate\Support\Facades\DB';

    /**
     * @param  array<class-string, string>  $models  model => table, only those to watch
     * @param  list<string>  $tables  tables to watch that have no model
     */
    public function __construct(private array $models, private array $tables = []) {}

    /** @return list<string> "method | Model::step.step", one for each unlimited query */
    public function unlimited(string $code): array
    {
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $tree = (new NodeTraverser(new NameResolver, new ParentConnectingVisitor))->traverse($tree);
        $found = [];
        foreach ((new NodeFinder)->find($tree, fn (Node $n) => $n instanceof Expr\StaticCall || $n instanceof Expr\New_ || self::isTable($n) || self::isRaw($n)) as $start) {
            if (($name = $this->starts($start)) === null) {
                continue;
            }
            $steps = self::steps($start);
            if (array_filter($steps, fn ($s) => in_array(self::nameOf($s), self::NOT_A_READ, true)) !== []) {
                continue;
            }
            if (str_ends_with($name, '(raw)') || ! $this->isLimited($steps)) {
                $found[] = self::method($start).' | '.$name.'::'.implode('.', array_map(fn ($s) => self::nameOf($s) ?? '{?}', $steps));
            }
        }

        return $found;
    }

    /** What a query started here reads, or null when it isn't one to watch. */
    private function starts(Node $n): ?string
    {
        if (self::isRaw($n)) {
            return 'DB (raw)';
        }
        if (self::isTable($n)) {
            return $this->table($n);
        }
        if ($n instanceof Expr\New_) {
            $class = $n->class instanceof Node\Name ? $this->classOf($n->class, $n) : null;

            // (new Employer)->newQuery(): only when something is called on it.
            return isset($this->models[$class]) && self::steps($n) !== [] ? class_basename($class) : null;
        }
        /** @var Expr\StaticCall $n */
        $step = self::nameOf($n);
        if (! $n->class instanceof Node\Name) {
            // $class::whereKey(…): which model is known only at run time.
            // $request::… is the framework's own class, not a model.
            return $n->class instanceof Expr\Variable && $n->class->name === 'request' ? null : '$'.($n->class instanceof Expr\Variable && is_string($n->class->name) ? $n->class->name : 'class');
        }
        $class = $this->classOf($n->class, $n);
        if ($class === self::DB) {
            // DB::query()->from('employees'): the table is named one step later.
            return $step === 'query' && in_array('from', array_map(self::nameOf(...), self::steps($n)), true) ? 'DB (raw)' : null;
        }
        // The model's own static methods are read where they are written, except a scope (called with no scope prefix, so not a static method).
        if (! isset($this->models[$class])
            || (method_exists($class, (string) $step) && (new \ReflectionMethod($class, $step))->isStatic() && str_starts_with((new \ReflectionMethod($class, $step))->getDeclaringClass()->getName(), 'App\\'))) {
            return null;
        }

        return class_basename($class);
    }

    private function table(Node $n): ?string
    {
        /** @var Expr\StaticCall|Expr\MethodCall $n */
        $first = $n->getArgs()[0]->value ?? null;
        if (! $first instanceof String_) {
            return 'table {?}';   // worked out at run time
        }
        $names = [$first->value];
        foreach (self::steps($n) as $step) {
            $joined = str_contains(strtolower((string) self::nameOf($step)), 'join') ? ($step->getArgs()[0]->value ?? null) : null;
            $joined instanceof String_ && $names[] = $joined->value;
        }
        $names = array_map(fn (string $name) => preg_split('/\s+/', trim($name))[0], $names);

        return array_intersect($names, [...$this->models, ...$this->tables]) !== [] ? 'table '.$names[0] : null;
    }

    /** Whole SQL written out, on DB or on one of its connections: always listed. */
    private static function isRaw(Node $n): bool
    {
        return in_array(self::nameOf($n), self::RAW, true) && self::isOnDb($n);
    }

    /** DB::table(…), or table(…) on a connection. */
    private static function isTable(Node $n): bool
    {
        return self::nameOf($n) === 'table' && self::isOnDb($n);
    }

    private static function isOnDb(Node $n): bool
    {
        $on = $n instanceof Expr\MethodCall && self::nameOf($n->var) === 'connection' ? $n->var : $n;

        return $on instanceof Expr\StaticCall && $on->class instanceof Node\Name && $on->class->toString() === self::DB;
    }

    /** @return list<Expr\StaticCall|Expr\MethodCall|Expr\NullsafeMethodCall> the start (if it is a call) and every call chained on it */
    private static function steps(Node $start): array
    {
        $steps = $start instanceof Expr\New_ ? [] : [$start];
        for ($at = $start; ($up = $at->getAttribute('parent')) !== null; $at = $up) {
            if (! ($up instanceof Expr\MethodCall || $up instanceof Expr\NullsafeMethodCall) || $up->var !== $at) {
                break;
            }
            $steps[] = $up;
        }

        return $steps;
    }

    private function isLimited(array $steps): bool
    {
        $limited = false;
        foreach ($steps as $step) {
            $name = (string) self::nameOf($step);
            if (str_starts_with($name, 'orWhere') || str_starts_with($name, 'union')) {
                return false;
            }
            $limited = $limited || $this->limits($name, $step->isFirstClassCallable() ? [] : $step->getArgs());
        }

        return $limited;
    }

    /** @param  list<Node\Arg>  $args */
    private function limits(string $name, array $args): bool
    {
        $values = array_map(fn (Node\Arg $a) => $a->value, $args);
        if (in_array($name, self::SCOPES, true)) {
            return $values !== [] && ! self::isFromTheRequest($values[0]);
        }
        if (in_array($name, ['whereKey', 'find', 'findOrFail', 'findMany'], true)) {
            return isset($values[0]) && self::isRecordInHand($values[0]);
        }
        if (! in_array($name, ['where', 'whereIn'], true) || count($values) < 2 || ! $values[0] instanceof String_) {
            return false;
        }
        if (isset($values[2]) && $name === 'where' && ! ($values[1] instanceof String_ && $values[1]->value === '=')) {
            return false;
        }
        // ->where('employer_id', $id, boolean: 'or') and the like.
        if (count($values) > 3 || ($name === 'whereIn' && count($values) > 2)) {
            return false;
        }
        $column = substr((string) strrchr('.'.$values[0]->value, '.'), 1);
        $value = end($values);

        return ! self::isFromTheRequest($value) && ! self::isNothing($value)
            && (in_array($column, self::LIMITS, true) || ($column === 'id' && self::isRecordInHand($value)));
    }

    private static function isNothing(Expr $value): bool
    {
        return $value instanceof Expr\ConstFetch && strtolower($value->name->toString()) === 'null';
    }

    /** $employee->id or $row->employer_id: the key of a record already read. Never a request's field, nor a plain number or array. */
    private static function isRecordInHand(Expr $value): bool
    {
        return ($value instanceof Expr\PropertyFetch || $value instanceof Expr\NullsafePropertyFetch) && $value->name instanceof Node\Identifier
            && ($value->name->toString() === 'id' || str_ends_with($value->name->toString(), '_id')) && ! self::isFromTheRequest($value);
    }

    /** $request->employer_id, $request->input('x'), $data['x'], request('x'), and anything built from them. $request->user() is who is signed in, not what they typed. */
    private static function isFromTheRequest(Expr $value): bool
    {
        return (new NodeFinder)->findFirst($value, function (Node $n) {
            if ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name && $n->name->toString() === 'request') {
                return $n->getArgs() !== [];
            }
            if ($n instanceof Expr\ArrayDimFetch) {
                return $n->var instanceof Expr\Variable && in_array($n->var->name, ['data', 'input', 'validated', '_GET', '_POST', '_REQUEST'], true);
            }
            $on = $n instanceof Expr\PropertyFetch || $n instanceof Expr\MethodCall ? $n->var : null;
            $isRequest = ($on instanceof Expr\Variable && $on->name === 'request') || ($on instanceof Expr\PropertyFetch && self::nameOf($on) === 'request')
                || ($on instanceof Expr\FuncCall && $on->name instanceof Node\Name && $on->name->toString() === 'request');

            return $isRequest && ($n instanceof Expr\PropertyFetch || in_array(self::nameOf($n), self::FROM_THE_REQUEST, true));
        }) !== null;
    }

    private function classOf(Node\Name $name, Node $at): string
    {
        if (! in_array(strtolower($name->toString()), ['self', 'static'], true)) {
            return $name->toString();
        }
        for (; $at !== null; $at = $at->getAttribute('parent')) {
            if ($at instanceof Node\Stmt\ClassLike) {
                return $at->namespacedName?->toString() ?? '';
            }
        }

        return '';
    }

    private static function nameOf(Node $n): ?string
    {
        return ($n->name ?? null) instanceof Node\Identifier ? $n->name->toString() : null;
    }

    /** The function or method it is written in, or "file" (a view, a route file). */
    private static function method(Node $n): string
    {
        for (; $n !== null; $n = $n->getAttribute('parent')) {
            if ($n instanceof Node\Stmt\ClassMethod) {
                return $n->name->toString();
            }
        }

        return 'file';
    }
}
