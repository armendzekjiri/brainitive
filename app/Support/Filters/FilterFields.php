<?php

namespace App\Support\Filters;

/**
 * The fields, operators and functions of the filter language (v1.56.0) — the single list the parser, the
 * compiler, the builder and the editor's suggestions read. A new field is an entry here plus its SQL in
 * FilterCompiler::clause() (and, to sort by it, in FilterCompiler::ORDER).
 */
final class FilterFields
{
    /** Operators as the tree stores them. */
    public const OPS = ['=', '!=', '<', '<=', '>', '>=', '~', '!~', 'in', 'not in', 'empty', 'not empty'];

    private const SET = ['=', '!=', 'in', 'not in'];

    private const EMPTY = ['empty', 'not empty'];

    private const COMPARE = ['=', '!=', '<', '<=', '>', '>='];

    /**
     * key => label, type (what its values are), ops, sortable, aliases.
     * Types: project, board, status, category, type, priority, user, label, sprint, release, issue, text,
     * number, date (a day), datetime (a moment).
     */
    public const FIELDS = [
        'project' => ['label' => 'Project', 'type' => 'project', 'ops' => self::SET, 'sortable' => true],
        'board' => ['label' => 'Board', 'type' => 'board', 'ops' => self::SET],
        'status' => ['label' => 'Status', 'type' => 'status', 'ops' => self::SET, 'sortable' => true],
        'statusCategory' => ['label' => 'Status category', 'type' => 'category', 'ops' => self::SET, 'aliases' => ['category']],
        'type' => ['label' => 'Type', 'type' => 'type', 'ops' => self::SET, 'sortable' => true, 'aliases' => ['issuetype']],
        'priority' => ['label' => 'Priority', 'type' => 'priority', 'ops' => [...self::SET, ...self::EMPTY], 'sortable' => true],
        'assignee' => ['label' => 'Assignee', 'type' => 'user', 'ops' => [...self::SET, ...self::EMPTY], 'sortable' => true],
        'reporter' => ['label' => 'Reporter', 'type' => 'user', 'ops' => [...self::SET, ...self::EMPTY]],
        'creator' => ['label' => 'Created by', 'type' => 'user', 'ops' => [...self::SET, ...self::EMPTY]],
        'label' => ['label' => 'Label', 'type' => 'label', 'ops' => [...self::SET, ...self::EMPTY], 'aliases' => ['labels']],
        'sprint' => ['label' => 'Sprint', 'type' => 'sprint', 'ops' => [...self::SET, ...self::EMPTY]],
        'release' => ['label' => 'Release', 'type' => 'release', 'ops' => [...self::SET, ...self::EMPTY], 'aliases' => ['fixversion', 'version']],
        'parent' => ['label' => 'Parent', 'type' => 'issue', 'ops' => [...self::SET, ...self::EMPTY]],
        'key' => ['label' => 'Key', 'type' => 'issue', 'ops' => self::SET, 'sortable' => true, 'aliases' => ['issue', 'issuekey']],
        'title' => ['label' => 'Title', 'type' => 'text', 'ops' => ['~', '!~', '=', '!='], 'sortable' => true, 'aliases' => ['summary']],
        'description' => ['label' => 'Description', 'type' => 'text', 'ops' => ['~', '!~', ...self::EMPTY]],
        'text' => ['label' => 'Any text', 'type' => 'text', 'ops' => ['~', '!~']],
        'points' => ['label' => 'Story points', 'type' => 'number', 'ops' => [...self::COMPARE, ...self::EMPTY], 'sortable' => true, 'aliases' => ['storypoints']],
        'created' => ['label' => 'Created', 'type' => 'datetime', 'ops' => self::COMPARE, 'sortable' => true],
        'updated' => ['label' => 'Updated', 'type' => 'datetime', 'ops' => self::COMPARE, 'sortable' => true],
        'due' => ['label' => 'Due date', 'type' => 'date', 'ops' => [...self::COMPARE, ...self::EMPTY], 'sortable' => true, 'aliases' => ['duedate']],
        'start' => ['label' => 'Start date', 'type' => 'date', 'ops' => [...self::COMPARE, ...self::EMPTY], 'sortable' => true, 'aliases' => ['startdate']],
        'resolved' => ['label' => 'Resolved', 'type' => 'datetime', 'ops' => [...self::COMPARE, ...self::EMPTY], 'sortable' => true, 'aliases' => ['completed', 'done']],
    ];

    /** Function => the field types it is a value for, and what it means. */
    public const FUNCTIONS = [
        'me' => ['types' => ['user'], 'label' => 'me()', 'help' => 'You', 'aliases' => ['currentuser']],
        'now' => ['types' => ['date', 'datetime'], 'label' => 'now()', 'help' => 'This moment'],
        'today' => ['types' => ['date', 'datetime'], 'label' => 'today()', 'help' => 'Today', 'aliases' => ['startofday']],
        'startofweek' => ['types' => ['date', 'datetime'], 'label' => 'startOfWeek()', 'help' => 'Monday of this week'],
        'endofweek' => ['types' => ['date', 'datetime'], 'label' => 'endOfWeek()', 'help' => 'Sunday of this week'],
        'startofmonth' => ['types' => ['date', 'datetime'], 'label' => 'startOfMonth()', 'help' => 'The 1st of this month'],
        'endofmonth' => ['types' => ['date', 'datetime'], 'label' => 'endOfMonth()', 'help' => 'The last day of this month'],
        'startofyear' => ['types' => ['date', 'datetime'], 'label' => 'startOfYear()', 'help' => 'January 1st'],
        'opensprints' => ['types' => ['sprint'], 'label' => 'openSprints()', 'help' => 'Sprints that are running', 'aliases' => ['activesprint', 'activesprints']],
        'futuresprints' => ['types' => ['sprint'], 'label' => 'futureSprints()', 'help' => 'Sprints not started yet'],
        'closedsprints' => ['types' => ['sprint'], 'label' => 'closedSprints()', 'help' => 'Completed sprints'],
    ];

    /** The three status categories, with the words people write for them. */
    public const CATEGORIES = [
        'todo' => ['label' => 'To do', 'words' => ['todo', 'to do', 'to-do', 'open', 'new']],
        'in_progress' => ['label' => 'In progress', 'words' => ['in progress', 'inprogress', 'in_progress', 'doing', 'started']],
        'done' => ['label' => 'Done', 'words' => ['done', 'closed', 'resolved', 'complete', 'completed']],
    ];

    /** The field a written name means (any case, with aliases), or null. */
    public static function canonical(string $name): ?string
    {
        static $map = null;
        if ($map === null) {
            foreach (self::FIELDS as $key => $field) {
                $map[strtolower($key)] = $key;
                foreach ($field['aliases'] ?? [] as $alias) {
                    $map[strtolower($alias)] = $key;
                }
            }
        }

        return $map[strtolower($name)] ?? null;
    }

    /** The function a written name means, or null. */
    public static function func(string $name): ?string
    {
        static $map = null;
        if ($map === null) {
            foreach (self::FUNCTIONS as $key => $function) {
                $map[$key] = $key;
                foreach ($function['aliases'] ?? [] as $alias) {
                    $map[$alias] = $key;
                }
            }
        }

        return $map[strtolower($name)] ?? null;
    }

    public static function category(string $word): ?string
    {
        $word = mb_strtolower(trim($word));
        foreach (self::CATEGORIES as $key => $category) {
            if (in_array($word, $category['words'], true)) {
                return $key;
            }
        }

        return null;
    }

    /** What the builder and the editor need to know about the language. */
    public static function forFrontend(): array
    {
        return [
            'fields' => collect(self::FIELDS)->map(fn (array $field, string $key) => [
                'key' => $key, 'label' => $field['label'], 'type' => $field['type'], 'ops' => $field['ops'], 'sortable' => $field['sortable'] ?? false,
            ])->values()->all(),
            'functions' => collect(self::FUNCTIONS)->map(fn (array $function, string $key) => [
                'key' => $key, 'label' => $function['label'], 'help' => $function['help'], 'types' => $function['types'],
            ])->values()->all(),
            'categories' => collect(self::CATEGORIES)->map(fn (array $category, string $key) => ['key' => $key, 'label' => $category['label']])->values()->all(),
        ];
    }
}
