<?php

namespace Blutrixx\GeneratorEngine\Tests\Unit\Targets\Bootbox;

use Blutrixx\GeneratorEngine\Targets\Bootbox\ApiRenderer;
use Blutrixx\GeneratorEngine\Targets\Bootbox\BootboxGenerator;
use Blutrixx\GeneratorEngine\Targets\Bootbox\Imports;
use Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger;
use Blutrixx\GeneratorEngine\Targets\Bootbox\Slots;
use Blutrixx\GeneratorEngine\Tests\Unit\Core\ArrayModuleResolver;
use Blutrixx\GeneratorEngine\Core\ModuleSpec;
use Blutrixx\GeneratorEngine\Tests\Unit\Core\CoreTest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The Bootbox target (P123): slots, imports, the manifest, the rendered bodies and the contract guard. */
class BootboxTargetTest extends TestCase
{
    private const FILE = "<?php\n\nnamespace App\\X;\n\nuse A\\B;\n\nclass X\n{\n    // keep me\n    // @generated:rules begin\n    'old' => [],\n    // @generated:rules end\n    // and me\n}\n";

    public function test_a_slot_is_replaced_and_nothing_else_moves(): void
    {
        $out = Slots::fill(self::FILE, 'rules', "    'new' => ['x'],\n    'two' => [],\n");
        $this->assertStringContainsString("// @generated:rules begin\n    'new' => ['x'],\n    'two' => [],\n    // @generated:rules end", $out);
        $this->assertSame(str_replace("    'old' => [],\n", '', self::FILE), Slots::fill(self::FILE, 'rules', ''));
        $outside = fn (string $t) => Slots::strip(preg_replace('/begin\n.*?\n(\s*\/\/ @generated:rules end)/s', "begin\n$1", $t));
        $this->assertSame($outside(self::FILE), $outside($out));
        $this->assertSame(['rules'], Slots::names($out));
    }

    public function test_a_missing_or_doubled_slot_fails_by_name(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("X.php: no slot 'casts'");
        Slots::fill(self::FILE, 'casts', '', 'X.php');
    }

    public function test_imports_go_after_the_last_import_once(): void
    {
        $out = Imports::add(self::FILE, ['C\\D', 'A\\B', 'C\\D']);
        $this->assertStringContainsString("use A\\B;\nuse C\\D;\n", $out);
        $this->assertSame(1, substr_count($out, 'use C\\D;'));
        $this->assertSame($out, Imports::add($out, ['C\\D']));
    }

    public function test_the_manifest_gets_only_the_generators_keys(): void
    {
        $base = ['key' => 'Tasks', 'tier' => 'Custom', 'group' => 'Work', 'enabled' => true, 'description' => 'Tasks', 'scope' => 'location', 'menu' => [['title' => 'Tasks', 'url' => 'tasks', 'icon' => 'Circle', 'section' => null, 'position' => 50]]];
        $spec = CoreTest::tasks(['icon' => 'ListChecks', 'description' => 'Example', 'search' => ['rank' => 7], 'scope' => 'organisation']);
        $out = ManifestMerger::merge($base, $spec, new ArrayModuleResolver);
        foreach (['key', 'tier', 'group', 'enabled', 'scope'] as $k) {
            $this->assertSame($base[$k], $out[$k]);
        }
        $this->assertSame('ListChecks', $out['menu'][0]['icon']);
        $this->assertSame('tasks', $out['menu'][0]['url']);
        $this->assertSame(['module' => 'Projects', 'label' => 'title'], $out['references']['project_id']);
        $this->assertArrayNotHasKey('location_id', $out['references']);
        $this->assertSame(7, $out['search']['rank']);
        // no presenter or scope method names: a generated module cannot add them, and global search 500'd on a missing one
        $this->assertArrayNotHasKey('sub', $out['search']);
        $this->assertArrayNotHasKey('scope', $out['search']);
        $this->assertSame('task_statuses', $out['workflows']['task']['table']);
        $this->assertStringStartsWith("{\n  \"key\": \"Tasks\"", ManifestMerger::encode($out));
    }

    public function test_the_lists_csv_has_the_web_lists_columns_and_words(): void // P123 contract 4, D188
    {
        $spec = CoreTest::tasks(['columns' => [
            ['name' => 'name', 'type' => 'string', 'length' => 200],
            ['name' => 'task_status_id', 'type' => 'workflow'],
            ['name' => 'due_date', 'type' => 'date', 'nullable' => true],
            ['name' => 'kind', 'type' => 'enum', 'values' => ['small', 'big']],
            ['name' => 'urgent', 'type' => 'boolean'],
            ['name' => 'hours', 'type' => 'integer', 'nullable' => true],
            ['name' => 'meta', 'type' => 'json', 'nullable' => true],
            ['name' => 'project_module_id', 'type' => 'foreignId', 'relatedModule' => 'Projects'],
        ]]);
        $csv = (new ApiRenderer($spec, new ArrayModuleResolver))->render()['slots']['Services/TasksCsv.php']['csv-columns'];
        $this->assertSame(<<<'PHP'
                    $status = self::statuses('task', $t);

                    return [
                        [$t->t('tasks.columns.name'), fn (array $r) => $r['name']],
                        [$t->t('tasks.columns.status'), fn (array $r) => $status[$r['task_status_id']] ?? ''],
                        [$t->t('tasks.columns.due'), fn (array $r) => $t->day($r['due_date'])],
                        [$t->t('tasks.columns.kind'), fn (array $r) => ($r['kind'] ?? '') === '' ? '' : $t->t('tasks.values.kind.'.$r['kind'])],
                        [$t->t('tasks.columns.urgent'), fn (array $r) => $r['urgent'] ? $t->t('listToolbar.yes') : $t->t('listToolbar.no')],
                        [$t->t('tasks.columns.hours'), fn (array $r) => ExportText::str($r['hours'])],
                        [$t->t('tasks.columns.projectModule'), fn (array $r) => $r['project_module']['title'] ?? ''],
                        [$t->t('tasks.columns.location'), fn (array $r) => $r['location']['name'] ?? ''],
                        [$t->t('tasks.columns.created'), fn (array $r) => $t->day($r['created_at'])],
                    ];

            PHP, $csv); // a JSON column is never in the list (P125); a two-word link reads the API's snake_case key and its module's label column
    }

    public function test_bodies_spell_the_rules_in_bootbox_terms(): void
    {
        $r = (new ApiRenderer(CoreTest::tasks(), new ArrayModuleResolver))->render();
        $create = $r['slots']['Services/TasksCreateService.php']['rules'];
        $this->assertStringContainsString("'name' => ['required', 'string', 'max:200', 'unique_in_org:tasks,name'],", $create);
        $this->assertStringContainsString("'assignee_id' => ['nullable', 'integer', 'exists:users,id', new UserInThisOrganization],", $create);
        $this->assertStringContainsString("'project_id' => ['required', 'integer', 'exists_in_org:projects,id'],", $create);
        $this->assertStringContainsString('"unique_in_org:tasks,name,{$id}"', $r['slots']['Services/TasksEditService.php']['rules']);
        $this->assertContains('App\Platform\Rules\UserInThisOrganization', $r['imports']['Services/TasksCreateService.php']);
        $this->assertContains('App\Modules\Kernel\System\WorkflowStatuses\WorkflowStatuses', $r['imports']['Services/TasksListService.php']);
        $this->assertStringContainsString("public function project(): BelongsTo\n    {\n        return \$this->belongsTo(ProjectsModel::class, 'project_id');", $r['slots']['TasksModel.php']['relations']);
        $this->assertStringContainsString("'project_id' => ProjectsModel::factory(),", $r['slots']['TasksFactory.php']['definition']);
        $this->assertStringNotContainsString('assignee_id', $r['slots']['TasksFactory.php']['definition']);
        // the parent's model is imported: a child's test builds the parent through this factory
        $this->assertContains('App\\Modules\\Custom\\Work\\Projects\\ProjectsModel', $r['imports']['TasksFactory.php']);
        $this->assertStringContainsString("\$table->unique(['organization_id', 'name']);", $r['slots']['MIGRATION']['columns']);
        $this->assertArrayHasKey('Migrations/DATE_000000_create_task_statuses_table.php', $r['files']);

        $global = (new ApiRenderer(CoreTest::tasks(['scope' => 'global', 'workflow' => null, 'columns' => [['name' => 'name', 'type' => 'string', 'unique' => true]]]), new ArrayModuleResolver))->render();
        $this->assertStringContainsString("'unique:tasks,name'", $global['slots']['Services/TasksCreateService.php']['rules']);
        $this->assertStringContainsString("\$table->unique('name');", $global['slots']['MIGRATION']['columns']);
        $this->assertSame([], $global['files']);
    }

    public function test_the_contract_guard_refuses_a_contract_it_does_not_know(): void
    {
        $dir = sys_get_temp_dir().'/gen-contract-'.uniqid();
        mkdir($dir);
        try {
            file_put_contents("{$dir}/kit.json", '{"generator_contract": 21}');
            $this->assertSame(21, BootboxGenerator::contract("{$dir}/kit.json"));
            foreach (['{"generator_contract": 17}', '{"generator_contract": 22}', '{}'] as $kit) {
                file_put_contents("{$dir}/kit.json", $kit);
                try {
                    BootboxGenerator::contract("{$dir}/kit.json");
                    $this->fail("accepted {$kit}");
                } catch (RuntimeException $e) {
                    $this->assertStringContainsString('this generator writes for 21', $e->getMessage());
                }
            }
        } finally {
            @unlink("{$dir}/kit.json");
            @rmdir($dir);
        }
    }

    public function test_a_sync_document_keeps_its_items_on_the_phone_with_their_price(): void // P130
    {
        $spec = CoreTest::tasks(['phone' => true, 'sync' => true, 'lines' => ['kind' => 'sale', 'item_module' => 'Projects', 'item_price' => 'price']]);
        $manifest = \Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger::merge(['key' => 'Tasks', 'menu' => [], 'sync' => []], $spec, new ArrayModuleResolver);
        $this->assertSame(['Users', 'Locations', ['module' => 'Projects', 'columns' => ['price']]], $manifest['sync']['reference']);
    }

    public function test_contract_15_keys_reach_the_manifest_and_are_checked(): void
    {
        $merge = fn (ModuleSpec $spec, array $manifest = ['key' => 'Tasks', 'menu' => []]) => \Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger::merge($manifest, $spec, new ArrayModuleResolver);
        // the workflow's name is what Settings calls it
        $wf = ['key' => 'task', 'name' => 'Tasks', 'name_sw' => 'Kazi', 'statuses' => [['code' => 'open', 'label' => 'Open']]];
        $this->assertSame(['name', 'name_sw', 'table', 'statuses'], array_keys($merge(CoreTest::tasks(['workflow' => $wf]))['workflows']['task']));
        $this->assertSame(['table', 'statuses'], array_keys($merge(CoreTest::tasks())['workflows']['task']));
        // a form opened with settings: each field with the module whose record it names
        $this->assertSame(['location_id' => 'Locations', 'assignee_id' => 'Users'], $merge(CoreTest::tasks(['form_context' => ['location_id', 'assignee_id']]))['form_context']);
        $this->assertArrayNotHasKey('form_context', $merge(CoreTest::tasks(), ['key' => 'Tasks', 'menu' => [], 'form_context' => ['x' => 'Y']]));
        // a file of records: the fields it may fill, required as the form requires them
        $import = $merge(CoreTest::tasks(['import' => ['fields' => ['name', 'description', 'task_status_id', 'due_date', 'assignee_id', 'location_id'], 'match' => ['name']]]))['import'];
        $this->assertSame([
            ['key' => 'name', 'label' => 'tasks.columns.name', 'required' => true],
            ['key' => 'description', 'label' => 'tasks.columns.description'],
            ['key' => 'task_status_id', 'label' => 'tasks.columns.status', 'choices' => 'workflow'],
            ['key' => 'due_date', 'label' => 'tasks.columns.due'],
            ['key' => 'assignee_id', 'label' => 'tasks.columns.assignee', 'by' => ['email', 'name']],
            ['key' => 'location_id', 'label' => 'tasks.columns.location', 'required' => true, 'by' => ['name', 'code']],
        ], $import['fields']);
        $this->assertSame(['name'], $import['match']);
        $this->assertArrayNotHasKey('import', $merge(CoreTest::tasks(), ['key' => 'Tasks', 'menu' => [], 'import' => ['fields' => []]]));

        foreach ([['form_context' => ['name']], ['form_context' => ['nope_id']], ['scope' => 'organization', 'form_context' => ['location_id']],
            ['import' => ['fields' => []]], ['import' => ['fields' => ['nope']]], ['import' => ['fields' => ['name'], 'match' => ['description']]]] as $bad) {
            try {
                CoreTest::tasks($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('generator.json', $e->getMessage());
            }
        }
    }

    public function test_the_calendar_key_names_date_columns_and_is_the_generators_in_the_manifest(): void // P128
    {
        $merge = fn (ModuleSpec $spec, array $manifest = ['key' => 'Tasks', 'menu' => []]) => \Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger::merge($manifest, $spec, new ArrayModuleResolver);
        $this->assertSame(['start' => 'due_date'], $merge(CoreTest::tasks(['calendar' => ['start' => 'due_date']]))['calendar']);
        $this->assertSame(['start' => 'created_at', 'end' => 'due_date'], $merge(CoreTest::tasks(['calendar' => ['start' => 'created_at', 'end' => 'due_date']]))['calendar']);
        $this->assertArrayNotHasKey('calendar', $merge(CoreTest::tasks(), ['key' => 'Tasks', 'menu' => [], 'calendar' => ['start' => 'due_date']])); // dropped from the spec

        foreach ([['start' => 'name'], ['start' => 'due_date', 'end' => 'assignee_id'], ['end' => 'due_date'], ['start' => 'due_date', 'colour' => 'red'], 'due_date'] as $bad) {
            try {
                CoreTest::tasks(['calendar' => $bad]);
                $this->fail('accepted calendar '.json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('P128', $e->getMessage());
            }
        }
    }

    public function test_an_action_says_the_statuses_it_applies_from(): void // P84 amended 2026-11-22, contract 8
    {
        // found rebuilding the V1 demo: an approved expense could be submitted again, a draft marked paid
        $wf = ['key' => 'task', 'statuses' => [['code' => 'open', 'label' => 'Open'], ['code' => 'doing', 'label' => 'Doing'], ['code' => 'done', 'label' => 'Done']]];
        $spec = CoreTest::tasks(['workflow' => $wf, 'actions' => ['finish' => ['label' => 'Finish', 'button' => 'header', 'status' => 'done', 'from' => ['open', 'doing']]]]);
        $manifest = \Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger::merge(['key' => 'Tasks', 'menu' => []], $spec, new ArrayModuleResolver);
        $this->assertSame(['open', 'doing'], $manifest['actions']['finish']['from']);
        $web = (new \Blutrixx\GeneratorEngine\Targets\Bootbox\WebRenderer($spec, new ArrayModuleResolver))->render()['slots']['module.ts']['actions'];
        $this->assertStringContainsString("from: { workflow: 'task', column: 'task_status_id', codes: ['open', 'doing'] }", $web);
        $phone = (new \Blutrixx\GeneratorEngine\Targets\Bootbox\PhoneRenderer(CoreTest::tasks(['workflow' => $wf, 'phone' => true, 'actions' => ['finish' => ['label' => 'Finish', 'status' => 'done', 'from' => ['open']]]]), new ArrayModuleResolver))->render()['slots']['module.ts']['actions'];
        $this->assertStringContainsString("from: ['open']", $phone);
        // without it, nothing is written: it applies in every status
        $this->assertArrayNotHasKey('from', \Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger::merge(['key' => 'Tasks', 'menu' => []], CoreTest::tasks(['actions' => ['finish' => ['label' => 'Finish']]]), new ArrayModuleResolver)['actions']['finish']);

        foreach ([
            [['from' => ['closed']], "actions.finish.from: 'closed' is not a status of the module's workflow"],
            [['from' => 'open'], 'actions.finish.from lists the workflow statuses it applies from'],
            [['from' => []], 'actions.finish.from lists the workflow statuses it applies from'],
        ] as [$more, $why]) {
            try {
                CoreTest::tasks(['actions' => ['finish' => ['label' => 'Finish'] + $more]]);
                $this->fail('refused: '.$why);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
        try {
            CoreTest::tasks(['workflow' => null, 'columns' => [['name' => 'name', 'type' => 'string']], 'actions' => ['finish' => ['label' => 'Finish', 'from' => ['open']]]]);
            $this->fail('from needs a workflow');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('from names statuses, but the module has no workflow', $e->getMessage());
        }
    }

    public function test_what_waits_for_approval_and_the_forms_words_reach_the_manifest(): void
    {
        $merge = fn (array $over) => \Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger::merge(['key' => 'Tasks', 'menu' => []], CoreTest::tasks($over), new ArrayModuleResolver);
        $m = $merge([
            'create' => ['approval' => false, 'approval_why' => 'The form takes a password.'],
            'edit' => ['approval' => false], // no reason: the Owner may still switch it on
            'delete' => ['approval' => true, 'effect' => 'The task is gone.'],
            'actions' => [
                'finish' => ['label' => 'Finish', 'approval' => false, 'approval_why' => 'It only prints.'],
                'close' => ['label' => 'Close', 'approval' => 'on'],
                'hold' => ['label' => 'Hold', 'approval' => false],
            ],
        ]);
        $this->assertSame(['approval' => false, 'approval_why' => 'The form takes a password.'], $m['create']);
        $this->assertArrayNotHasKey('edit', $m);
        $this->assertSame(['approval' => 'on', 'effect' => 'The task is gone.'], $m['delete']);
        $this->assertSame(['label' => 'Finish', 'button' => 'more', 'approval_why' => 'It only prints.', 'approval' => false], $m['actions']['finish']);
        $this->assertTrue($m['actions']['close']['approval']);
        $this->assertArrayNotHasKey('approval', $m['actions']['hold']);
        $this->assertSame('tasks.form.due', $m['fields']['due_date']);
        $this->assertSame('tasks.form.assignee', $m['fields']['assignee_id']);
        $this->assertSame('tasks.form.location', $m['fields']['location_id']);

        foreach ([['create' => ['approval' => 'sometimes']], ['delete' => ['approval' => 'on', 'approval_why' => 'x']], ['edit' => ['steps' => 2]]] as $bad) {
            try {
                $merge($bad);
                $this->fail('refused: '.json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('approval', $e->getMessage());
            }
        }
    }

    public function test_actions_reach_the_manifest_their_services_and_a_contract_test(): void
    {
        $spec = BootboxWebTest::withActions();
        $manifest = \Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger::merge(['key' => 'Tasks', 'menu' => []], $spec, new ArrayModuleResolver);
        $this->assertSame([
            'close' => ['label' => 'Close', 'icon' => 'CircleCheck', 'button' => 'header', 'confirm' => true, 'bulk' => true, 'approval' => true, 'effect' => 'The task is marked Done.'],
            'reassign' => ['label' => 'Reassign', 'button' => 'more', 'fields' => true],
        ], $manifest['actions']);
        // P127: an action open to API keys says so in its entry; the platform opens its route
        $open = \Blutrixx\GeneratorEngine\Targets\Bootbox\ManifestMerger::merge(['key' => 'Tasks', 'menu' => []], CoreTest::tasks(['actions' => ['finish' => ['label' => 'Finish', 'apikey' => true]]]), new ArrayModuleResolver);
        $this->assertSame(['label' => 'Finish', 'button' => 'more', 'apikey' => true], $open['actions']['finish']);

        $r = (new ApiRenderer($spec, new ArrayModuleResolver))->render();
        $close = $r['once']['Services/TasksCloseService.php'];
        $this->assertStringContainsString('class TasksCloseService extends ModuleAction', $close);
        $this->assertStringContainsString("throw new ApplicationException('This task is already Done.');", $close);
        $this->assertStringContainsString("\$record->update([\$record::statusColumn() => app(WorkflowStatuses::class)->id('task', 'done')]);", $close);
        $reassign = $r['once']['Services/TasksReassignService.php'];
        $this->assertStringContainsString("'assignee_id' => ['required', 'integer', 'exists:users,id', new UserInThisOrganization],", $reassign);
        $this->assertStringContainsString('use App\\Platform\\Rules\\UserInThisOrganization;', $reassign);
        $this->assertStringContainsString('$record->update($data);', $reassign);

        $test = $r['files']['Tests/TasksActionsContractTest.php'];
        $this->assertStringContainsString("foreach (['close', 'reassign'] as \$action)", $test);
        $this->assertStringContainsString("foreach (['reassign' => ['assignee_id']] as \$action => \$fields)", $test);
        $this->assertStringContainsString("foreach (['close'] as \$action)", $test);
        $this->assertArrayNotHasKey('Tests/TasksActionsContractTest.php', (new ApiRenderer(CoreTest::tasks(), new ArrayModuleResolver))->render()['files']);
    }

    /** @return array<string, array{0: array, 1: string}> */
    public static function badActions(): array
    {
        return [
            'a wizard' => [['go' => ['label' => 'Go', 'wizard' => ['enabled' => true]]], 'wizards are not in the Bootbox target yet'],
            'a page' => [['go' => ['label' => 'Go', 'uiType' => 'page']], 'page actions'],
            'no label' => [['go' => ['icon' => 'X']], 'needs a label'],
            'a field not a column' => [['go' => ['label' => 'Go', 'fields' => [['field' => 'reason']]]], "list the module's own column names"],
            'bulk with fields' => [['go' => ['label' => 'Go', 'fields' => ['name'], 'bulk' => true]], 'a bulk action takes no fields'],
            'an unknown status' => [['go' => ['label' => 'Go', 'status' => 'gone']], "is not a status of the module's workflow"],
            'a snake key' => [['send_now' => ['label' => 'Go']], 'camelCase'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badActions')]
    public function test_the_spec_refuses_what_an_action_cannot_say(array $actions, string $message): void
    {
        $this->expectExceptionMessage($message);
        CoreTest::tasks(['actions' => $actions]);
    }

    public function test_the_starting_test_gets_the_labels_rules_as_rows(): void // contract 20
    {
        $cases = fn (array $over) => (new ApiRenderer(CoreTest::tasks($over), new ArrayModuleResolver))->render()['slots']['Tests/TasksTest.php']['cases'];
        $label = fn (array $more) => ['workflow' => null, 'columns' => [['name' => 'name', 'type' => 'string'] + $more, ['name' => 'code', 'type' => 'string']]];

        $this->assertSame(<<<'PHP'
                        'no name' => [['name' => ''], 'name'],
                        'a name of 200 characters, the limit' => [['name' => str_repeat('a', 200)], null],
                        'a name of 201 characters' => [['name' => str_repeat('a', 201)], 'name'],
                        'a name another Task has' => [['name' => 'Taken'], 'name', 'Taken'],
                        'a description of 5000 characters, the limit' => [['description' => str_repeat('a', 5000)], null],
                        'a description of 5001 characters' => [['description' => str_repeat('a', 5001)], 'description'],
                        'no project_id' => [['project_id' => null], 'project_id'],
                        'no location_id' => [['location_id' => null], 'location_id'],

            PHP, $cases([]));
        // unique only together with another column: the same name alone is allowed, so no row says it is refused
        $this->assertStringNotContainsString('another Task has', $cases($label(['length' => 160]) + ['unique' => [['name', 'code']]]));
        // a short label: the taken one fits it, or the test's first create would be refused for its length
        $this->assertStringContainsString("[['name' => 'Tak'], 'name', 'Tak']", $cases($label(['length' => 3, 'unique' => true])));
    }

    public function test_the_starting_test_refuses_another_organizations_records(): void // contract 21
    {
        $render = fn (array $over) => (new ApiRenderer(CoreTest::tasks($over), new ArrayModuleResolver([
            'Users' => ['users', 'App\Modules\Core\People\Users\UsersModel', 'name', false],
            'Locations' => ['locations', 'App\Modules\Core\Places\Locations\LocationsModel', 'name', true],
            'Projects' => ['projects', 'App\Modules\Custom\Work\Projects\ProjectsModel', 'title', true, 'organization'],
            'Countries' => ['countries', 'App\Modules\Core\Places\Countries\CountriesModel', 'name', false],
        ])))->render();
        $to = fn (string $name, string $module, array $more = []) => ['name' => $name, 'type' => 'foreignId', 'relatedModule' => $module, 'nullable' => true] + $more;
        $name = ['name' => 'name', 'type' => 'string'];

        $r = $render(['workflow' => null, 'columns' => [$name, $to('assignee_id', 'Users'), $to('made_by_id', 'Users', ['fill' => 'user']), $to('country_id', 'Countries'), $to('depot_id', 'Locations'), $to('project_id', 'Projects')]]);
        $related = $r['slots']['Tests/TasksTest.php']['related'];
        $this->assertStringStartsWith("\n    /** A record of another organization", $related);
        // optional fields too; shared reference data and what the system fills are nobody's to refuse
        $this->assertStringContainsString(<<<'PHP'
                    $theirs = [
                        'assignee_id' => $this->makeUserIn($other, 'viewer')->id,
                        'depot_id' => $other->id,
                        'project_id' => ProjectsModel::factory()->create(['organization_id' => $other->id])->id,
                        'location_id' => $other->id,
                    ];
            PHP, $related);
        $this->assertContains('App\Modules\Custom\Work\Projects\ProjectsModel', $r['imports']['Tests/TasksTest.php']);

        $none = $render(['scope' => 'organization', 'workflow' => null, 'columns' => [$name, $to('country_id', 'Countries')]]);
        $this->assertSame('', $none['slots']['Tests/TasksTest.php']['related']);
    }

    public function test_a_document_with_lines_and_a_number(): void
    {
        $spec = CoreTest::tasks([
            'workflow' => ['key' => 'task', 'statuses' => [['code' => 'open', 'label' => 'Open'], ['code' => 'done', 'label' => 'Done']]],
            'number' => ['column' => 'number', 'prefix' => 'TK'],
            'lines' => ['kind' => 'sale', 'item_module' => 'Projects', 'item_price' => 'price', 'editable_status' => 'open'],
        ]);
        $r = (new ApiRenderer($spec, new ArrayModuleResolver))->render();
        $model = $r['slots']['TasksModel.php'];
        $this->assertSame("    use HasDocumentLines, HasDocumentNumber, HasWorkflowStatus;\n", $model['traits']);
        $this->assertStringContainsString("public const LINES = ['model' => TasksLineModel::class, 'key' => 'task_id', 'columns' => ['item_id', 'qty', 'price', 'disc', 'vat'], 'kind' => 'sale', 'prices_include_vat' => false, 'editable_status' => 'open'];", $model['constants']);
        $this->assertStringContainsString("changed only while it is Open. */", $model['constants']);
        $this->assertStringContainsString("public const NUMBER = ['column' => 'number', 'prefix' => 'TK'];", $model['constants']);
        $this->assertStringContainsString("'total' => 'decimal:2'", $model['casts']);
        $this->assertStringContainsString("\$table->string('number', 30)->unique();", $r['slots']['MIGRATION']['columns']);
        $this->assertStringContainsString("'item_id' => ['required', 'integer', 'exists_in_org:projects,id'],", $r['slots']['Services/TasksCreateService.php']['rules']);
        $this->assertStringContainsString('], false),', $r['slots']['Services/TasksEditService.php']['rules']);
        $this->assertStringContainsString("'lines.item:id,uuid,title'," /* the item module's own label column */ , $r['slots']['Services/TasksViewService.php']['with']);
        $this->assertStringContainsString("'lines' => [['id' => 'l1', 'item_id' => ProjectsModel::factory()", $r['slots']['Tests/TasksTest.php']['fields']);
        $this->assertArrayHasKey('TasksLineModel.php', $r['files']);
        $this->assertArrayHasKey('Migrations/DATE_235959_create_task_lines_table.php', $r['files']);

        // stock: quantities only, no totals, no price rules
        $stock = (new ApiRenderer(CoreTest::tasks(['lines' => ['kind' => 'stock', 'item_module' => 'Projects']]), new ArrayModuleResolver))->render();
        $this->assertStringNotContainsString("'price'", $stock['slots']['Services/TasksCreateService.php']['rules']);
        $this->assertStringNotContainsString("'total'", $stock['slots']['Services/TasksCreateService.php']['rules']);
        $this->assertStringNotContainsString('subtotal', $stock['slots']['MIGRATION']['columns']);
    }

    /** @return array<string, array{0: array, 1: string}> */
    public static function badLines(): array
    {
        return [
            'inline items' => [['inline_items' => [['key' => 'x']]], "declare them with 'lines'"],
            'no item module' => [['lines' => ['kind' => 'sale']], 'lines.item_module'],
            'an unknown kind' => [['lines' => ['kind' => 'rent', 'item_module' => 'Projects']], 'sale, purchase or stock'],
            'an unknown status' => [['lines' => ['item_module' => 'Projects', 'editable_status' => 'gone']], "is not a status of the module's workflow"],
            'lots' => [['lines' => ['item_module' => 'Projects', 'lots' => true]], 'lines.lots is not in the Bootbox target yet'],
            'a total of its own' => [['columns' => [['name' => 'name', 'type' => 'string'], ['name' => 'total', 'type' => 'decimal']], 'lines' => ['item_module' => 'Projects']], 'a priced document keeps its own total'],
            'a number in the columns' => [['number' => ['column' => 'name', 'prefix' => 'X']], 'made by the server'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badLines')]
    public function test_the_spec_refuses_what_lines_cannot_say(array $over, string $message): void
    {
        $this->expectExceptionMessage($message);
        CoreTest::tasks($over);
    }

    public function test_a_spec_that_disagrees_with_the_manifest_about_sync_is_refused(): void // P123: sync is the scaffolder's
    {
        $root = sys_get_temp_dir().'/gen-sync-'.uniqid();
        $dir = "{$root}/api/app/Modules/Custom/Work/Tasks";
        mkdir($dir, 0755, true);
        file_put_contents("{$root}/kit.json", '{"generator_contract": 21}');
        $spec = "{$root}/tasks.json";
        $generator = new BootboxGenerator("{$root}/api", new \Blutrixx\GeneratorEngine\Tests\Unit\Core\ArrayModuleResolver, fn () => $this->fail('the skeleton exists'), fn () => null);
        try {
            foreach ([
                [['key' => 'Tasks'], ['sync' => true], 'Tasks is not a sync module'],
                [['key' => 'Tasks', 'sync' => []], [], 'Tasks is a sync module'],
            ] as [$manifest, $extra, $says]) {
                file_put_contents("{$dir}/module.json", json_encode($manifest));
                file_put_contents($spec, json_encode(['module_name' => 'Tasks', 'module_group_name' => 'Work', 'columns' => [['name' => 'name', 'type' => 'string']], 'phone' => true] + $extra));
                try {
                    $generator->generate($spec);
                    $this->fail("generated despite: {$says}");
                } catch (\RuntimeException $e) {
                    $this->assertStringStartsWith($says, $e->getMessage());
                }
            }
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    public function test_the_product_root_is_beside_the_api_or_the_api_itself(): void // P136
    {
        $root = sys_get_temp_dir().'/gen-root-'.uniqid();
        mkdir("{$root}/api", 0755, true);
        try {
            $this->assertSame($root, BootboxGenerator::productRoot("{$root}/api"), 'api/ beside the apps');
            file_put_contents("{$root}/api/kit.json", '{}');
            $this->assertSame("{$root}/api", BootboxGenerator::productRoot("{$root}/api"), 'the api is the product: its kit.json is in it');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function apiOnlyLayouts(): array
    {
        return ['the api in api/, no apps beside it' => ['api'], 'the api at the root, a stray web/ above it' => ['']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('apiOnlyLayouts')]
    public function test_a_product_without_the_apps_gets_the_api_side_only(string $api): void // P136
    {
        $outer = sys_get_temp_dir().'/gen-parts-'.uniqid();
        $root = "{$outer}/product";
        $app = $api === '' ? $root : "{$root}/{$api}";
        mkdir($app, 0755, true);
        mkdir("{$outer}/web/scripts", 0755, true); // not the product's: never used
        mkdir("{$outer}/phone", 0755, true);
        file_put_contents("{$root}/kit.json", '{"generator_contract": 21}');
        $said = [];
        $generator = new BootboxGenerator($app, new \Blutrixx\GeneratorEngine\Tests\Unit\Core\ArrayModuleResolver, fn () => $this->fail('no artisan'), fn () => null,
            function (string $line) use (&$said) {
                $said[] = $line;
            },
            fn (array $args, string $cwd) => $this->fail("node ran in {$cwd}: the product has no web or phone app"));
        try {
            $spec = CoreTest::tasks(['phone' => true]);
            $this->assertSame([], $generator->generateApps($spec, new \Blutrixx\GeneratorEngine\Tests\Unit\Core\ArrayModuleResolver));
            $this->assertSame(['no web app in this product: its web screens are left out', 'no phone app in this product: its phone screens are left out'], $said);
        } finally {
            exec('rm -rf '.escapeshellarg($outer));
        }
    }

    public function test_a_product_with_the_phone_and_no_web_still_gets_the_phone_screens(): void // P136
    {
        $root = sys_get_temp_dir().'/gen-phone-'.uniqid();
        mkdir("{$root}/api", 0755, true);
        mkdir("{$root}/phone/ui", 0755, true);
        file_put_contents("{$root}/kit.json", '{"generator_contract": 21}');
        $ran = [];
        $generator = new BootboxGenerator("{$root}/api", new \Blutrixx\GeneratorEngine\Tests\Unit\Core\ArrayModuleResolver, fn () => $this->fail('no artisan'), fn () => null, null,
            function (array $args, string $cwd) use (&$ran) {
                $ran[] = $cwd;

                return 1; // the scaffolder is not there: generatePhone stops, which proves it was reached
            });
        try {
            $generator->generateApps(CoreTest::tasks(['phone' => true]), new \Blutrixx\GeneratorEngine\Tests\Unit\Core\ArrayModuleResolver);
            $this->fail('the phone side was not reached');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("no phone app at {$root}/phone/ui", $e->getMessage());
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
        $this->assertSame([], $ran, 'the web side was left out');
    }

    public function test_a_sync_module_names_what_it_points_at_and_sync_stays_an_object(): void // P126
    {
        $spec = CoreTest::tasks(['scope' => 'location', 'phone' => true, 'sync' => true, 'workflow' => null, 'columns' => [
            ['name' => 'name', 'type' => 'string'],
            ['name' => 'assignee_id', 'type' => 'foreignId', 'relatedModule' => 'Users', 'nullable' => true],
        ]]);
        $resolver = new \Blutrixx\GeneratorEngine\Tests\Unit\Core\ArrayModuleResolver;
        $merged = ManifestMerger::merge(['key' => 'Tasks', 'sync' => ['keep' => ['days' => 30]]], $spec, $resolver);
        $this->assertSame(['keep' => ['days' => 30], 'reference' => ['Users', 'Locations']], $merged['sync'], 'keep is the scaffolder\'s');

        $bare = CoreTest::tasks(['scope' => 'organisation', 'phone' => true, 'sync' => true, 'workflow' => null, 'columns' => [['name' => 'name', 'type' => 'string']]]);
        $json = ManifestMerger::encode(ManifestMerger::merge(json_decode('{"key": "Tasks", "sync": {}}', true), $bare, $resolver));
        $this->assertStringContainsString('"sync": {', $json);
        $this->assertStringNotContainsString('"sync": []', $json);

        $plain = CoreTest::tasks(['scope' => 'organisation', 'workflow' => null, 'columns' => [['name' => 'name', 'type' => 'string']]]);
        $this->assertArrayNotHasKey('sync', ManifestMerger::merge(['key' => 'Tasks'], $plain, $resolver));
    }
}
