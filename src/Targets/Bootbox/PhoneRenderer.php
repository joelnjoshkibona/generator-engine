<?php

namespace Blutrixx\GeneratorEngine\Targets\Bootbox;

use Blutrixx\GeneratorEngine\Core\ColumnTypes;
use Blutrixx\GeneratorEngine\Core\ModuleResolver;
use Blutrixx\GeneratorEngine\Core\ModuleSpec;
use Blutrixx\GeneratorEngine\Core\ValidationRules;
use Illuminate\Support\Str;

/**
 * The phone's body of a Bootbox module (D7, P123, P124): the slots of the phone scaffolder's skeleton
 * (mobile/resources/spa: make:module --generated). The list (label, a second line, a status pill, the status quick tabs)
 * and the form sheet with every core field from the phone's own pickers (OptionPick, DateField, RecordPick, Toggle),
 * never a native one; the phone store's rules (P104); the labels.
 */
final class PhoneRenderer
{
    private const I2 = '  ';

    private const I4 = '    ';

    private const I6 = '      ';

    private const I8 = '        ';

    private const I10 = '          ';

    private const I12 = '            ';

    private string $ns;

    private string $kebab;

    private string $s;

    public function __construct(private readonly ModuleSpec $spec, private readonly ModuleResolver $modules)
    {
        $this->kebab = $spec->route();
        $this->ns = Str::camel(str_replace('-', '_', $this->kebab));
        $this->s = Str::studly($this->kebab);
    }

    /** @return array{slots: array<string, array<string, string>>, imports: array<string, array<string, list<string>>>, rules: string, locales: array{en: array<string, string>, sw: array<string, string>, sw_fallback: array<string, string>}} */
    public function render(): array
    {
        $s = $this->s;
        $slots = $imports = [];
        $slots['screens/types.ts'] = $this->types();
        [$slots["screens/{$s}Page.vue"], $imports["screens/{$s}Page.vue"]] = $this->page();
        [$slots["screens/{$s}Sheet.vue"], $imports["screens/{$s}Sheet.vue"]] = $this->sheet();
        [$slots["screens/{$s}DetailPage.vue"], $imports["screens/{$s}DetailPage.vue"]] = $this->detail();
        // P133: a place in the bottom bar only when the spec gives one (phone.tab, by order)
        $order = $this->spec->phoneTab();
        $tabs = $order === null ? "  tabs: [],\n" : "  tabs: [{ key: '{$this->kebab}', title: '{$this->ns}.title', icon, path: '/{$this->kebab}', perm: '{$this->spec->key()}.list', order: {$order} }],\n";
        $slots['module.ts'] = ['menu' => "const icon = '{$this->spec->icon()}'\n", 'tabs' => $tabs, 'actions' => $this->actions(), 'forms' => $this->forms(), 'tab-on' => $this->tabOn()];

        return ['slots' => $slots, 'imports' => $imports, 'rules' => $this->rules(), 'saving' => $this->saving(), 'locales' => $this->locales()];
    }

    /** The phone's flat label keys: `due_date` → `due`, `assignee_id` → `assignee`, the workflow's column → `status`. */
    private function short(array $c): string
    {
        if (ColumnTypes::kind($c) === 'workflow') {
            return 'status';
        }
        if ($c['name'] === $this->spec->labelColumn()) {
            return $c['name'];
        }

        return Str::camel(preg_replace('/_(id|date|at)$/', '', $c['name']));
    }

    /** The words the module itself has in its phone locale file (make-module.mjs, and the ones locales() adds). */
    private const MODULE_WORDS = ['title', 'empty', 'loadFailed', 'new', 'edit', 'save', 'saved', 'delete', 'keep', 'deleteTitle', 'deleteText', 'deleted', 'lines', 'values', 'tabs', 'sections', 'fields'];

    /** A field's label key: its short name, or `fields.<short>` when the module has a word of that name (`title` is the module's own name). */
    private function word(array $c): string
    {
        $short = $this->short($c);

        return in_array($short, self::MODULE_WORDS, true) ? "fields.{$short}" : $short;
    }

    /** The columns of the form, the location last for a location-scoped module (P12). */
    private function fields(): array
    {
        $cols = $this->spec->columns();
        if ($this->spec->scope() === 'location') {
            $cols[] = ['name' => 'location_id', 'type' => 'foreignId', 'relatedModule' => 'Locations', 'nullable' => false, '_location' => true];
        }

        return $cols;
    }

    private function tsType(array $c): string
    {
        $base = match (ColumnTypes::kind($c)) {
            'integer', 'decimal', 'workflow' => 'number',
            'foreign' => 'number | string', // a link: an id, or the uuid of a record made on the phone (P130)
            'boolean' => 'boolean',
            'enum' => implode(' | ', array_map(fn ($v) => "'{$v}'", $c['values'] ?? [])) ?: 'string',
            'json' => 'unknown',
            'media' => 'string', // the server's media uuid, or `local:<id>` for a file kept on the phone
            default => 'string',
        };

        return ! empty($c['nullable']) ? "{$base} | null" : $base;
    }

    /** @return array<string, string> */
    private function types(): array
    {
        $row = '';
        foreach ($this->fields() as $c) {
            $row .= self::I2."{$c['name']}: ".$this->tsType($c)."\n";
        }
        $links = [];
        foreach ($this->fields() as $c) {
            if (ColumnTypes::kind($c) === 'foreign') {
                $rel = ColumnTypes::relationKey($c['name']); // the key the API sends it under
                $row .= self::I2."{$rel}?: Link | null\n";
                $links[] = $this->modules->labelColumn($c['relatedModule']);
            }
        }
        if ($this->spec->lines() !== null) {
            $row .= self::I2."lines?: import('@/components/app/documents/lines').SavedLine[]\n";
            if ($this->spec->priced()) {
                $row .= self::I2."subtotal?: number | string | null\n".self::I2."tax?: number | string | null\n".self::I2."total?: number | string | null\n";
            }
        }
        $types = '';
        if ($links !== []) {
            $fields = implode('', array_map(fn ($l) => "  {$l}: string\n", array_values(array_unique(['name', ...$links]))));
            $types .= "/** A related record as the API sends it: its label. */\nexport interface Link {\n  id: number\n  uuid: string\n{$fields}}\n";
        }
        if (($wf = $this->spec->workflow()) !== null) {
            $types .= ($types === '' ? '' : "\n")."/** the {$wf['key']} workflow's statuses as the module declares them, for phone mode. */\n"
                .'export const STATUSES: import(\'@/app/lib/workflowStatuses\').DeclaredStatus[] = ['."\n";
            foreach ($wf['statuses'] as $st) {
                $sw = isset($st['label_sw']) ? "'".addslashes($st['label_sw'])."'" : 'null';
                $types .= self::I2."{ code: '{$st['code']}', label: '".addslashes($st['label'])."', label_sw: {$sw}, tone: '".($st['tone'] ?? 'muted')."', sort_order: ".((int) ($st['sort_order'] ?? 0)).', is_terminal: '.(! empty($st['is_terminal']) ? 'true' : 'false').(isset($st['locked']) ? ', locked: '.($st['locked'] ? 'true' : 'false') : '')." },\n";
            }
            $types .= "]\n";
        }

        return ['row' => $row, 'types' => $types];
    }

    private function wfColumn(): ?array
    {
        foreach ($this->spec->columns() as $c) {
            if (ColumnTypes::kind($c) === 'workflow') {
                return $c;
            }
        }

        return null;
    }

    /** @return array{0: array<string, string>, 1: array<string, list<string>>} */
    private function page(): array
    {
        $ns = $this->ns;
        $lc = $this->spec->labelColumn();
        $imports = [];
        $setup = '';
        $wf = $this->wfColumn();
        $dates = array_values(array_filter($this->spec->columns(), fn ($c) => in_array(ColumnTypes::kind($c), ['date', 'datetime'], true)));
        if ($wf !== null || $dates !== []) {
            $setup .= "const { locale } = useI18n()\n";
        }
        if ($wf !== null) {
            $imports['@/app/lib/workflowStatuses'] = ['TONES', 'useWorkflow'];
            $imports['./types'] = ['STATUSES'];
            $setup .= "const statuses = useWorkflow('{$this->spec->workflow()['key']}', STATUSES)\n";
        }
        if ($dates !== []) {
            $imports['@/app/i18n'] = ['intl']; // contract 15: dates follow the language through one place
            $setup .= "const day = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString(intl(locale.value), { day: 'numeric', month: 'short', year: 'numeric' }) : '')\n";
        }
        $tabs = '';
        if ($wf !== null) {
            $imports['vue'] = ['computed'];
            $imports['@/components/ui/Seg.vue'] = ['default:Seg'];
            $setup .= "/* the status quick tabs, All first; a tab filters the list by its status. */\n"
                ."const tab = ref('all')\n"
                ."const tabs = computed(() => [{ id: 'all', label: t('{$ns}.tabs.all') }, ...statuses.rows.value.map((s) => ({ id: String(s.id), label: statuses.label(s, locale.value) }))])\n"
                ."function pickTab(id: string) {\n  tab.value = id\n  if (id === 'all') delete L.state.filters.{$wf['name']}\n  else L.state.filters.{$wf['name']} = { operator: 'in', value: [Number(id)] }\n}\n";
            $tabs = self::I8."<div v-if=\"tabs.length > 1\" class=\"mb-3 overflow-x-auto\"><Seg :model-value=\"tab\" :tabs=\"tabs\" @update:model-value=\"pickTab\" /></div>\n";
        }
        // the second line: its dates, then the records it points at (not its location)
        $parts = array_map(fn ($c) => "day(row.{$c['name']})", $dates);
        foreach ($this->spec->foreignKeys() as $c) {
            $parts[] = 'row.'.ColumnTypes::relationKey($c['name']).'?.'.$this->modules->labelColumn($c['relatedModule']);
        }
        $second = $parts === [] ? '' : "<span class=\"block break-words text-xs text-muted-foreground\">{{ [".implode(', ', $parts)."].filter(Boolean).join(' · ') }}</span>";
        $cells = self::I12.'  '."<span class=\"min-w-0 flex-1\"><span class=\"block break-words text-sm font-medium\">{{ row.{$lc} }}</span>{$second}</span>\n";
        if ($wf !== null) {
            $n = $wf['name'];
            $cells .= self::I12.'  '."<span v-if=\"statuses.byId(row.{$n})\" :class=\"['shrink-0 rounded-md px-1.5 py-0.5 text-[11px] font-medium', TONES[statuses.byId(row.{$n})!.tone].cls]\">{{ statuses.label(statuses.byId(row.{$n})!, locale) }}</span>\n";
        }

        $slots = ['setup' => $setup, 'sort' => "const SORT = { sort: 'updated_at', order: 'desc' as const }\n", 'tabs' => $tabs, 'cells' => $cells];
        if ($this->spec->listAs() === 'grid') {
            // P133 (amended 2026-11-23): a gallery: the records as photos, three across; a photo opens full size, its caption the record
            $pic = Sections::pictureColumn($this->spec);
            $lc = $this->spec->labelColumn();
            $slots['list-as'] = "const gallery: boolean = true\n";
            $slots['gallery'] = self::I10."<PhotoGrid v-if=\"gallery\" :rows=\"L.rows.value\" :photo=\"(r) => r.{$pic}\" :caption=\"(r) => String(r.{$lc})\" testid=\"{$this->kebab}-gallery\" @open=\"openRow\" />\n";
            $imports['@/components/ui/PhotoGrid.vue'] = ['default:PhotoGrid'];
        }

        return [$slots, $imports];
    }

    /**
     * P129: the record page: its status pill, its facts (each column the form has, the location last where there is a
     * server), and the workflow the actions need to show a status at once.
     *
     * @return array{0: array<string, string>, 1: array<string, list<string>>}
     */
    private function detail(): array
    {
        $ns = $this->ns;
        $imports = [];
        $setup = '';
        $wf = $this->wfColumn();
        $dates = array_values(array_filter($this->spec->columns(), fn ($c) => in_array(ColumnTypes::kind($c), ['date', 'datetime'], true)));
        if ($wf !== null || $dates !== []) {
            $setup .= "const { locale } = useI18n()\n";
        }
        if ($wf !== null) {
            $imports['@/app/lib/workflowStatuses'] = ['TONES', 'useWorkflow'];
            $imports['./types'] = ['STATUSES'];
            $setup .= "const statuses = useWorkflow('{$this->spec->workflow()['key']}', STATUSES)\n";
        }
        if ($dates !== []) {
            $imports['@/app/i18n'] = ['intl']; // contract 15: dates follow the language through one place
            $setup .= "const day = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString(intl(locale.value), { day: 'numeric', month: 'short', year: 'numeric' }) : '')\n";
        }
        $header = '';
        if ($wf !== null) {
            $setup .= "const status = computed(() => statuses.byId(rec.value?.{$wf['name']}))\n"
                ."const workflow = { statuses, statusColumn: '{$wf['name']}' }\n"
                ."// A record in a locked status (approved, paid) is not edited\n"
                ."const locked = computed(() => !!status.value && statuses.locked(status.value))\n";
            $header = self::I6."<span v-if=\"status\" :class=\"['inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium', TONES[status.tone].cls]\" data-testid=\"record-status\"><span :class=\"['h-1.5 w-1.5 rounded-full', TONES[status.tone].dot]\"></span>{{ statuses.label(status, locale) }}</span>\n";
        } else {
            $setup .= "const workflow = {}\nconst locked = false\n";
            if (($st = Sections::statusLink($this->spec)) !== null) {
                // P133: a link to the platform's Statuses is the record's status pill, not a row among the facts
                $key = ColumnTypes::relationKey($st['name']);
                $header = self::I6."<span v-if=\"rec?.{$key}\" class=\"inline-flex items-center gap-1.5 rounded-full bg-muted px-2.5 py-0.5 text-xs font-medium text-muted-foreground\" data-testid=\"record-status\"><span class=\"h-1.5 w-1.5 rounded-full bg-muted-foreground\"></span>{{ rec.{$key}.".$this->modules->labelColumn('Statuses')." }}</span>\n";
            }
        }
        // contract 17: the page's top; a document with a total shows it there, large
        if ($this->spec->priced()) {
            $imports['@/components/app/documents/lines'] = ['documentTop'];
            $setup .= "// its total, large, at the top\nconst top = computed(() => documentTop(t, rec.value".($this->spec->lines()['prices_include_vat'] ? ', true' : '')."))\n";
        } else {
            $setup .= "const top = undefined\n";
        }
        // P133: the record's sections as titled cards; an empty optional field is left out, and so is a card with nothing.
        // P133 (amended 2026-11-23): a few fields in several sections merge into one Details card (Sections::compact)
        $picture = null;
        if (($pic = Sections::pictureColumn($this->spec)) !== null) {
            $picture = ["<Row v-if=\"rec?.{$pic}\" :k=\"t('{$ns}.{$this->word($this->spec->column($pic))}')\" data-testid=\"{$this->kebab}-{$pic}-file\"><MediaView :value=\"rec.{$pic}\" :size=\"56\" /></Row>", "rec?.{$pic}"];
            $imports['@/components/ui/MediaView.vue'] = ['default:MediaView'];
        }
        $icons = ['details' => 'ListChecks', 'amounts' => 'Banknote', 'links' => 'Link', 'dates' => 'CalendarDays'];
        $groups = [];
        $notes = '';
        foreach (Sections::overview($this->spec) as $section) {
            $k = $section['key'];
            if ($k === 'notes') {
                foreach ($section['entries'] as $e) {
                    $n = $e['col']['name'];
                    $req = empty($e['col']['nullable']);
                    $notes .= self::I6.'<Card'.($req ? '' : " v-if=\"rec?.{$n}\"")." :title=\"t('{$ns}.{$this->word($e['col'])}')\" icon=\"AlignLeft\"><p class=\"whitespace-pre-line py-2 text-sm\">{{ rec".($req ? '?' : '').".{$n} }}</p></Card>\n";
                }

                continue;
            }
            $g = ['title' => $section['custom'] ? "t('{$ns}.sections.{$k}')" : "t('phone.sections.{$k}')", 'icon' => $icons[$k] ?? 'LayoutList', 'rows' => [], 'present' => [], 'always' => false];
            foreach ($section['entries'] as $e) {
                if (isset($e['total'])) {
                    continue; // a document's total is its lines card's
                }
                [$row, $when, $more] = $this->phoneRow($e);
                $imports = array_merge($imports, $more);
                $g['rows'][] = $row;
                $when === null ? $g['always'] = true : $g['present'][] = $when;
            }
            if ($g['rows'] !== []) {
                $groups[] = $g;
            }
        }
        $card = function (string $title, string $icon, array $rows, array $present, bool $always): string {
            $open = self::I6.'<Card'.($always ? '' : ' v-if="'.implode(' || ', $present).'"')." :title=\"{$title}\" icon=\"{$icon}\">";

            // one row: the card's own check is enough
            return count($rows) === 1 ? $open.preg_replace('/^<Row v-if="[^"]*" /', '<Row ', $rows[0])."</Card>\n" : $open."\n".implode('', array_map(fn ($r) => self::I8.$r."\n", $rows)).self::I6."</Card>\n";
        };
        $facts = '';
        if (Sections::compact(array_map(fn ($g) => ['key' => $g['title'], 'rows' => count($g['rows'])], $groups), $picture !== null)) {
            $rows = [...($picture !== null ? [$picture[0]] : []), ...array_merge(...array_column($groups, 'rows'))];
            $present = [...($picture !== null ? [$picture[1]] : []), ...array_merge(...array_column($groups, 'present'))];
            $facts .= $card("t('phone.sections.details')", 'ListChecks', $rows, $present, in_array(true, array_column($groups, 'always'), true));
        } else {
            if ($picture !== null) {
                $facts .= $card("t('{$ns}.{$this->word($this->spec->column($pic))}')", 'Image', [$picture[0]], [$picture[1]], false);
            }
            foreach ($groups as $g) {
                $facts .= $card($g['title'], $g['icon'], $g['rows'], $g['present'], $g['always']);
            }
        }
        $facts .= $notes;

        $lines = '';
        if (($l = $this->spec->lines()) !== null) {
            $imports['@/components/app/documents/LinesCard.vue'] = ['default:LinesCard'];
            $lcol = $this->modules->labelColumn($l['item_module']);
            $lines = self::I6.'<LinesCard :lines="rec?.lines ?? []"'.($this->spec->priced() ? ' :totals="rec"' : ' :priced="false"').($l['prices_include_vat'] ? ' prices-include-vat' : '').($lcol !== 'name' ? " item-label=\"{$lcol}\"" : '')." />\n";
        }

        // contract 14: the page's Card and Row are imported only when its slots draw one (a record of a name and long text
        // draws no Row, a name alone neither: an import left unused fails the phone's typecheck)
        $drawn = $setup.$header.$facts.$lines;
        foreach (['Card', 'Row'] as $part) {
            if (preg_match('/<'.$part.'[\s>\/]/', $drawn)) {
                $imports["@/components/ui/{$part}.vue"] = ["default:{$part}"];
            }
        }

        return [['setup' => $setup, 'header' => $header, 'facts' => $facts, 'lines' => $lines], $imports];
    }

    /** P86, P130: this module as a tab on each parent's record page (module.ts `tabOn`). */
    private function tabOn(): string
    {
        $tabs = $this->spec->tabOn();
        if ($tabs === []) {
            return self::I2."tabOn: {},\n";
        }
        $out = self::I2."tabOn: {\n";
        foreach ($tabs as $parent => $t) {
            $parts = ["key: '{$t['key']}'", "via: '{$t['via']}'", "tab: '".str_replace("'", "\\'", $t['tab'])."'"];
            if (! empty($t['tab_sw'])) {
                $parts[] = "tab_sw: '".str_replace("'", "\\'", $t['tab_sw'])."'";
            }
            if ($this->spec->labelColumn() !== 'name') {
                $parts[] = "labelColumn: '{$this->spec->labelColumn()}'";
            }
            $parts[] = "path: '/{$this->kebab}'";
            $parts[] = "sheet: () => import('./screens/{$this->s}Sheet.vue')";
            $out .= self::I4."{$parent}: { ".implode(', ', $parts)." },\n";
        }

        return $out.self::I2."},\n";
    }

    /** P129: the module's declared actions as the phone draws them (module.ts), the same keys as module.json. */
    private function actions(): string
    {
        $actions = $this->spec->actions();
        if ($actions === []) {
            return self::I2."actions: {},\n";
        }
        $q = fn (string $v) => "'".str_replace("'", "\\'", $v)."'";
        $out = self::I2."actions: {\n";
        foreach ($actions as $key => $a) {
            $parts = ['label: '.$q($a['label'])];
            if ($a['label_sw'] !== null) {
                $parts[] = 'label_sw: '.$q($a['label_sw']);
            }
            if ($a['icon'] !== null) {
                $parts[] = 'icon: '.$q($a['icon']);
            }
            $parts[] = 'button: '.$q($a['button']);
            foreach (['confirm', 'danger', 'approval'] as $flag) {
                if ($a[$flag]) {
                    $parts[] = "{$flag}: true";
                }
            }
            if ($a['status'] !== null) {
                $parts[] = 'status: '.$q($a['status']);
            }
            if ($a['reverses'] !== null) {
                $parts[] = 'reverses: '.$q($a['reverses']); // it needs the server
            }
            if ($a['from'] !== null) {
                $parts[] = 'from: ['.implode(', ', array_map($q, $a['from'])).']'; // offered only from these statuses
            }
            if ($a['fields'] !== []) {
                $parts[] = 'fields: ['.implode(', ', array_map(fn (string $f) => $this->actionField($f, $q), $a['fields'])).']';
            }
            $out .= self::I4."{$key}: { ".implode(', ', $parts)." },\n";
        }

        return $out.self::I2."},\n";
    }

    /** One field an action asks for, by its column: its kind (P124's fields), its words, and what it picks from. */
    private function actionField(string $name, \Closure $q): string
    {
        $c = $this->spec->column($name) ?? ['name' => $name, 'type' => 'string'];
        $kind = match (ColumnTypes::kind($c)) {
            'foreign' => 'record',
            'date', 'datetime' => 'date',
            'enum', 'boolean' => 'option',
            'integer', 'decimal' => 'number',
            'text' => 'textarea',
            default => 'text',
        };
        $parts = ['key: '.$q($name), 'kind: '.$q($kind), 'label: '.$q(ColumnTypes::label($c))];
        if (isset($c['label_sw'])) {
            $parts[] = 'label_sw: '.$q((string) $c['label_sw']);
        }
        if ($kind === 'record') {
            $parts[] = 'module: '.$q((string) $c['relatedModule']);
        }
        if (ColumnTypes::kind($c) === 'enum') {
            $parts[] = 'options: ['.implode(', ', array_map(fn ($v) => '{ value: '.$q((string) $v).', label: '.$q(Str::headline(strtolower((string) $v))).' }', (array) ($c['values'] ?? []))).']';
        } elseif (ColumnTypes::kind($c) === 'boolean') {
            $parts[] = "options: [{ value: 1, label: 'Yes', label_sw: 'Ndiyo' }, { value: 0, label: 'No', label_sw: 'Hapana' }]";
        }

        return '{ '.implode(', ', $parts).' }';
    }

    /** @return array{0: array<string, string>, 1: array<string, list<string>>} */
    /**
     * P133: one fact's row on the phone's record page and when it shows: [row, presence check or null (always: a
     * required field shows "–" when empty), imports].
     *
     * @return array{0: string, 1: ?string, 2: array<string, list<string>>}
     */
    private function phoneRow(array $e): array
    {
        $ns = $this->ns;
        if (isset($e['location'])) {
            return ["<Row v-if=\"DATA_MODE !== 'phone'\" :k=\"t('{$ns}.location')\" :v=\"rec?.location?.".$this->modules->labelColumn('Locations')." || '–'\" />", "DATA_MODE !== 'phone'", ['@/app/data' => ['DATA_MODE']]];
        }
        $c = $e['col'];
        $n = $c['name'];
        $k = "t('{$ns}.{$this->word($c)}')";
        $req = empty($c['nullable']);
        $kind = ColumnTypes::kind($c);
        $imports = [];
        if (in_array($kind, ['integer', 'decimal'], true)) {
            $imports['@/app/lib/numbers'] = ['formatAmount'];
        }
        $scale = $kind === 'decimal' ? ', '.(int) ($c['scale'] ?? 2) : '';
        $mono = preg_match('/(^|_)(sku|code|ref|reference|no|number|barcode)$/', $n) === 1 ? ' mono' : '';
        if ($kind === 'boolean') {
            return ["<Row :k=\"{$k}\" :v=\"rec?.{$n} ? '✓' : '–'\" />", null, []];
        }
        if ($kind === 'media') {
            $imports['@/components/ui/MediaView.vue'] = ['default:MediaView'];

            return ["<Row v-if=\"rec?.{$n}\" :k=\"{$k}\" data-testid=\"{$this->kebab}-{$n}-file\"><MediaView :value=\"rec.{$n}\" :size=\"56\" /></Row>", "rec?.{$n}", $imports];
        }
        if ($req) {
            $v = match ($kind) {
                'date', 'datetime' => "day(rec?.{$n} ?? null) || '–'",
                'foreign' => 'rec?.'.ColumnTypes::relationKey($n).'?.'.$this->modules->labelColumn($c['relatedModule'])." || '–'",
                'integer', 'decimal' => ColumnTypes::isPercent($c) ? "rec?.{$n} != null ? `\${formatAmount(rec.{$n}{$scale})}%` : '–'" : "formatAmount(rec?.{$n}{$scale}) || '–'",
                default => "rec?.{$n} || '–'",
            };

            return ["<Row :k=\"{$k}\" :v=\"{$v}\"{$mono} />", null, $imports];
        }
        [$when, $v] = match ($kind) {
            'date', 'datetime' => ["rec?.{$n}", "day(rec.{$n})"],
            'foreign' => ['rec?.'.ColumnTypes::relationKey($n), 'rec.'.ColumnTypes::relationKey($n).'.'.$this->modules->labelColumn($c['relatedModule'])],
            'integer', 'decimal' => ["rec?.{$n} != null", ColumnTypes::isPercent($c) ? "`\${formatAmount(rec.{$n}{$scale})}%`" : "formatAmount(rec.{$n}{$scale})"],
            default => ["rec?.{$n}", "rec.{$n}"],
        };

        return ["<Row v-if=\"{$when}\" :k=\"{$k}\" :v=\"{$v}\"{$mono} />", $when, $imports];
    }

    /** Contract 16: the module's form, opened with settings; `fixable` is the spec's form_context (field: its module). */
    private function forms(): string
    {
        $fixable = [];
        foreach ($this->spec->formContext() as $field) {
            // the skeleton's location_id is not among the spec's columns
            $module = $field === 'location_id' ? 'Locations' : ($this->spec->column($field)['relatedModule'] ?? null);
            if ($module !== null) {
                $fixable[] = "{$field}: '{$module}'";
            }
        }

        return "  forms: { create: { component: () => import('./screens/{$this->s}Sheet.vue'), title: '{$this->ns}.new', fixable: ".($fixable === [] ? '{}' : '{ '.implode(', ', $fixable).' }')." } },\n";
    }

    private function sheet(): array
    {
        $ns = $this->ns;
        $k = $this->kebab;
        $imports = [];
        $setup = $state = $reset = $get = $apply = $input = $fields = '';
        $valid = $context = [];
        // P133 (amended 2026-11-23): the status as the web form has it (Sections::formStatuses): not on create, on edit only
        // the statuses no action leads to, left out when none is left; the lookup also serves the lines' lock
        ['byAction' => $byAction, 'inForm' => $statusInForm] = Sections::formStatuses($this->spec);
        if (($wf = $this->spec->workflow()) !== null && ($statusInForm || ($this->spec->lines()['editable_status'] ?? null) !== null)) {
            $imports['@/app/lib/workflowStatuses'] = ['useWorkflow'];
            $imports['./types'] = ['STATUSES'];
            $setup = ($statusInForm ? "const { locale } = useI18n()\n" : '')."const statuses = useWorkflow('{$wf['key']}', STATUSES)\n";
            if ($statusInForm) {
                $rows = $byAction === [] ? 'statuses.rows.value' : "statuses.rows.value.filter((s) => !['".implode("', '", $byAction)."'].includes(s.code))";
                $setup .= "const statusOptions = computed(() => {$rows}.map((s) => ({ value: s.id, label: statuses.label(s, locale.value) })))\n";
            }
        }
        $vias = array_column($this->spec->tabOn(), 'via');
        foreach ($this->fields() as $c) {
            if (ColumnTypes::kind($c) === 'json' || $this->spec->fill($c) !== null || (ColumnTypes::kind($c) === 'workflow' && ! $statusInForm)) {
                continue; // never a form field, on the phone either; P133: nor a column the system fills, nor a status set by actions alone
            }
            $n = $c['name'];
            $kind = ColumnTypes::kind($c);
            $nullable = ! empty($c['nullable']);
            $label = "t('{$ns}.{$this->word($c)}')";
            $err = self::I8."<ErrorLine :show=\"!!errors.{$n}\">{{ errors.{$n} }}</ErrorLine>\n";
            // contract 16: a field drawn as the form's settings say (locked, hidden, disabled), under its label
            $open = self::I6."<FormField name=\"{$n}\" :label=\"{$label}\" :context=\"context\">\n";
            $close = self::I6."</FormField>\n";
            $get .= self::I4."{$n}: {$n}.value,\n";
            if ($kind !== 'workflow') {
                $context[] = $n;
            }
            $apply .= self::I4."{$n}.value = p.{$n}\n";
            $dflt = fn (string $none): string => ($d = ColumnTypes::defaultValue($c)) === null ? $none : ColumnTypes::jsDefault($d); // a new record starts on the spec's default
            switch ($kind) {
                case 'workflow':
                    $state .= "const {$n} = ref<number | null>(null)\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} ?? null\n";
                    $input .= self::I8."...({$n}.value !== null ? { {$n}: {$n}.value } : {}),\n";
                    $fields .= self::I6."<div v-if=\"row\">\n".self::I8."<Label>{{ {$label} }}</Label>\n".self::I8."<OptionPick :model-value=\"{$n}\" :options=\"statusOptions\" :label=\"{$label}\" :placeholder=\"t('{$ns}.{$this->word($c)}First')\" testid=\"{$k}-{$n}\" @update:model-value=\"(v) => ({$n} = v === null ? null : Number(v))\" />\n".$err.self::I6."</div>\n";
                    $imports['@/components/ui/OptionPick.vue'] = ['default:OptionPick'];
                    $imports['@/components/ui/Label.vue'] = ['default:Label'];
                    break;
                case 'enum':
                    $state .= "const {$n} = ref<string | null>(null)\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} ?? ".$dflt('null')."\n";
                    $input .= self::I8."{$n}: {$n}.value,\n";
                    $options = '['.implode(', ', array_map(fn ($v) => "{ value: '{$v}', label: t('{$ns}.values.{$this->short($c)}.{$v}') }", array_values($c['values'] ?? []))).']';
                    $fields .= $open.self::I8."<OptionPick :model-value=\"{$n}\" :options=\"{$options}\" :label=\"{$label}\"".($nullable ? ' nullable' : '')." testid=\"{$k}-{$n}\" @update:model-value=\"(v) => ({$n} = v === null ? null : String(v))\" />\n".$err.$close;
                    $imports['@/components/ui/OptionPick.vue'] = ['default:OptionPick'];
                    if (! $nullable) {
                        $valid[] = "{$n}.value !== null";
                    }
                    break;
                case 'media':
                    // P131: Camera and Files; connected it uploads at once, otherwise the phone keeps it (sent after the record)
                    $state .= "const {$n} = ref<string | null>(null)\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} ?? null\n";
                    $input .= self::I8."{$n}: {$n}.value,\n";
                    $fields .= $open.self::I8."<MediaField v-model=\"{$n}\" :label=\"{$label}\" accept=\"".(($c['accept'] ?? 'image') === 'any' ? 'any' : 'image')."\" testid=\"{$k}-{$n}\" />\n".$err.$close;
                    $imports['@/components/ui/MediaField.vue'] = ['default:MediaField'];
                    break;
                case 'date':
                case 'datetime':
                    $state .= "const {$n} = ref<string | null>(null)\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} ?? null\n";
                    $input .= self::I8."{$n}: {$n}.value,\n";
                    $fields .= $open.self::I8."<DateField v-model=\"{$n}\" :label=\"{$label}\"".($nullable ? ' nullable' : '')." testid=\"{$k}-{$n}\" />\n".$err.$close;
                    $imports['@/components/ui/DateField.vue'] = ['default:DateField'];
                    if (! $nullable) {
                        $valid[] = "{$n}.value !== null";
                    }
                    break;
                case 'foreign':
                    $module = $c['relatedModule'];
                    $rel = ColumnTypes::relationKey($n);
                    $lcol = $this->modules->labelColumn($module);
                    $state .= "const {$n} = ref<number | string | null>(null)\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} ?? null\n";
                    $input .= self::I8."{$n}: {$n}.value,\n";
                    $pick = self::I8."<RecordPick v-model=\"{$n}\" module=\"{$module}\" :label=\"{$label}\"".($lcol !== 'name' ? " label-column=\"{$lcol}\"" : '')." :display=\"row?.{$rel}?.{$lcol}\"".($nullable ? ' nullable' : '')." testid=\"{$k}-{$n}\" />\n";
                    $imports['@/components/ui/RecordPick.vue'] = ['default:RecordPick'];
                    if (! empty($c['_location'])) {
                        // a phone with no server has no locations: the record is the phone's
                        $imports['@/app/data'] = ['DATA_MODE'];
                        $fields .= self::I6."<!-- a phone with no server has no locations: the record is the phone's -->\n"
                            .self::I6."<FormField v-if=\"DATA_MODE !== 'phone'\" name=\"{$n}\" :label=\"{$label}\" :context=\"context\">\n".$pick.$err.$close;
                        $valid[] = "(DATA_MODE === 'phone' || {$n}.value !== null)";
                        break;
                    }
                    if (in_array($n, $vias, true)) {
                        // P86, P130: made from its parent's tab, the link is the parent's, set and locked
                        $fields .= self::I6."<FormField v-if=\"!parent\" name=\"{$n}\" :label=\"{$label}\" :context=\"context\">\n".$pick.$err.$close;
                        if (! $nullable) {
                            $valid[] = "(!!props.parent || {$n}.value !== null)";
                        }
                        break;
                    }
                    $fields .= $open.$pick.$err.$close;
                    if (! $nullable) {
                        $valid[] = "{$n}.value !== null";
                    }
                    break;
                case 'boolean':
                    $state .= "const {$n} = ref(false)\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} ?? ".$dflt('false')."\n";
                    $input .= self::I8."{$n}: {$n}.value,\n";
                    $fields .= self::I6."<div class=\"flex items-center justify-between gap-3\">\n".self::I8."<span class=\"text-sm font-medium\">{{ {$label} }}</span>\n"
                        .self::I8."<Toggle v-model=\"{$n}\" :label=\"{$label}\" data-testid=\"{$k}-{$n}\" />\n".self::I6."</div>\n";
                    $imports['@/components/ui/Toggle.vue'] = ['default:Toggle'];
                    break;
                case 'integer':
                case 'decimal':
                    $state .= "const {$n} = ref('')\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} != null ? String(props.row.{$n}) : ".$dflt("''")."\n";
                    $input .= self::I8."{$n}: ".($nullable ? "{$n}.value === '' ? null : Number({$n}.value)" : "Number({$n}.value)").",\n";
                    $fields .= $open.self::I8."<input v-model=\"{$n}\" type=\"text\" inputmode=\"decimal\" :class=\"INPUT\" :aria-label=\"{$label}\" data-testid=\"{$k}-{$n}\" />\n".$err.$close;
                    $imports['@/app/lib/systemInput'][] = 'INPUT';
                    if (! $nullable) {
                        $valid[] = "{$n}.value !== ''";
                    }
                    break;
                case 'text':
                    $state .= "const {$n} = ref('')\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} ?? ".$dflt("''")."\n";
                    $input .= self::I8."{$n}: {$n}.value.trim()".($nullable ? ' || null' : '').",\n";
                    $fields .= $open.self::I8."<textarea v-model=\"{$n}\" :class=\"TEXTAREA\" :aria-label=\"{$label}\" data-testid=\"{$k}-{$n}\" />\n".$err.$close;
                    $imports['@/app/lib/systemInput'][] = 'TEXTAREA';
                    if (! $nullable) {
                        $valid[] = "{$n}.value.trim().length > 0";
                    }
                    break;
                default:
                    $state .= "const {$n} = ref('')\n";
                    $reset .= self::I2."{$n}.value = props.row?.{$n} ?? ".$dflt("''")."\n";
                    $input .= self::I8."{$n}: {$n}.value.trim()".($nullable ? ' || null' : '').",\n";
                    $fields .= $open.self::I8."<input v-model=\"{$n}\" type=\"text\" :class=\"INPUT\" :aria-label=\"{$label}\" data-testid=\"{$k}-{$n}\" />\n".$err.$close;
                    $imports['@/app/lib/systemInput'][] = 'INPUT';
                    if (! $nullable) {
                        $valid[] = "{$n}.value.trim().length > 0";
                    }
            }
        }

        if (($l = $this->spec->lines()) !== null) {
            // P115, P130: the document's lines, from the item module's catalogue; saved with it, the server's totals win
            $imports['@/components/app/documents/LinesField.vue'] = ['default:LinesField'];
            $imports['@/components/app/documents/lines'] = ['type SavedLine'];
            $state .= "const lines = ref<SavedLine[]>([])\n";
            $reset .= self::I2."lines.value = [...(props.row?.lines ?? [])]\n";
            $get .= self::I4."lines: lines.value,\n";
            $apply .= self::I4."lines.value = p.lines\n";
            // each line keeps its item's name for the phone's own copy (P130); the API saves only the line's columns
            $input .= self::I8."lines: lines.value,\n";
            $valid[] = 'lines.value.length > 0';
            $item = $l['item_module'];
            $attrs = "item-module=\"{$item}\"".($l['item_price'] ? " item-price=\"{$l['item_price']}\"" : '');
            $lcol = $this->modules->labelColumn($item);
            $attrs .= $lcol !== 'name' ? " item-label=\"{$lcol}\"" : '';
            $attrs .= $this->spec->priced() ? '' : ' :priced="false"';
            $attrs .= $l['prices_include_vat'] ? ' prices-include-vat' : '';
            $locked = '';
            if ($l['editable_status'] !== null && ($wf = $this->wfColumn()) !== null) {
                $locked = " :disabled=\"!!props.row && statuses.byId(props.row.{$wf['name']})?.code !== '{$l['editable_status']}'\"";
            }
            $fields .= self::I6."<LinesField v-model=\"lines\" {$attrs} :label=\"t('{$ns}.lines')\"{$locked} />\n";
        }

        if (isset($imports['@/app/lib/systemInput'])) {
            $imports['@/app/lib/systemInput'] = array_values(array_intersect(['INPUT', 'TEXTAREA'], $imports['@/app/lib/systemInput']));
        }

        return [[
            'setup' => $setup, 'state' => $state, 'reset' => $reset, 'draft-get' => $get, 'draft-apply' => $apply,
            'valid' => self::I2.'return '.($valid === [] ? 'true' : implode(' && ', $valid))."\n", 'input' => $input, 'fields' => $fields,
            // contract 16: a new record opened with settings takes them (the form's own fields, the workflow status left out)
            'context' => self::I2.'if (!props.row) applyContext(props.context, { '.implode(', ', $context)." })\n",
        ], $imports];
    }

    /** The phone store's save hook (P104): a document's totals worked out from its lines on the phone (P130). */
    private function saving(): string
    {
        if (! $this->spec->priced()) {
            return self::I8."return \$record;\n";
        }

        return self::I8.'return \\App\\Local\\LineTotals::apply($record, '.($this->spec->lines()['prices_include_vat'] ? 'true' : 'false').");\n";
    }

    /** The phone store's rules (P104): the API's, without the checks against tables the phone does not have. */
    private function rules(): string
    {
        $out = '';
        foreach (ValidationRules::for($this->spec, 'create', $this->modules) as $entry) {
            $parts = [];
            foreach ($entry['rules'] as $r) {
                if (is_string($r)) {
                    $parts[] = $r === 'required' ? "\$op === 'create' ? 'required' : 'sometimes'" : "'{$r}'";
                } elseif ($r['rule'] === 'in') {
                    $parts[] = "'in:".implode(',', $r['values'])."'";
                } // exists / unique: the server's to check (the phone has no such tables)
            }
            $col = $this->spec->column($entry['field']);
            if ($col !== null && ColumnTypes::kind($col) === 'foreign') {
                // a link: an id, or the uuid of a record made on the phone (P130); the server checks it on sync
                $parts = array_values(array_filter($parts, fn ($p) => $p !== "'integer'"));
            }
            $out .= self::I12."'{$entry['field']}' => [".implode(', ', $parts)."],\n";
        }
        if ($this->spec->lines() !== null) {
            $out .= self::I12."'lines' => [\$op === 'create' ? 'required' : 'sometimes', 'array'],\n";
        }
        if ($this->spec->scope() === 'location') {
            $out .= self::I12."'location_id' => ['nullable', 'integer'], // a phone with no server has no locations; the server requires it on sync\n";
        }

        return $out;
    }

    /** @return array{en: array<string, string>, sw: array<string, string>, sw_fallback: array<string, string>} */
    private function locales(): array
    {
        $en = $sw = $fallback = [];
        $sw_or = function (string $key, ?string $given, string $english) use (&$sw, &$fallback) {
            $given !== null ? $sw[$key] = $given : $fallback[$key] = $english;
        };
        foreach ($this->fields() as $c) {
            $short = $this->short($c);
            if (! empty($c['_location'])) {
                [$en['location'], $sw['location']] = ['Location', 'Mahali'];

                continue;
            }
            $label = $c['form_label'] ?? ColumnTypes::label($c);
            $en[$this->word($c)] = $label;
            $sw_or($this->word($c), $c['label_sw'] ?? null, $label);
            foreach (ColumnTypes::kind($c) === 'enum' ? ($c['values'] ?? []) : [] as $v) {
                $en["values.{$short}.{$v}"] = ColumnTypes::valueLabel($c, (string) $v);
                $sw_or("values.{$short}.{$v}", $c['values_sw'][$v] ?? null, ColumnTypes::valueLabel($c, (string) $v));
            }
            if (ColumnTypes::kind($c) === 'workflow') {
                [$en["{$short}First"], $sw["{$short}First"]] = ['The first status', 'Hali ya kwanza'];
            }
        }
        if ($this->wfColumn() !== null) {
            [$en['tabs.all'], $sw['tabs.all']] = ['All', 'Zote'];
        }
        if (isset($this->spec->raw()['labels_sw'])) {
            $sw['title'] = $this->spec->raw()['labels_sw'];
        }
        if (isset($en['fields.title'])) { // the skeleton, and engines before v3.31.1, wrote the field's label over the module's name
            $en['title'] = $this->spec->recordLabels();
            $sw['title'] ??= $en['title'];
        }
        if (($l = $this->spec->lines()) !== null) {
            $en['lines'] = 'Lines';
            $sw_or('lines', $l['label_sw'], 'Lines');
        }

        return ['en' => $en, 'sw' => $sw, 'sw_fallback' => $fallback];
    }
}
