<script setup>
import { computed, nextTick, ref } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import { Badge, Button, Card, Header, Panel, Text } from '@statamic/cms/ui';
import { kinds, outcomes, states } from './link-health.js';

/**
 * Link Health utility (UAMS-Web/uams-statamic#174).
 *
 * Shows what the last full scan stored, one page at a time from the server. Some Control Panel
 * components render their props as HTML, so an address, a title or a reason is only ever put in a
 * template here, which escapes it. An address is shown as text, not as a link: it is known not to
 * work, or is one the link checker may not open.
 */
const props = defineProps(['run', 'list', 'filters', 'explanation', 'sites', 'collections', 'can', 'urls', 'errors']);

const busy = ref(false);
const open = ref(null);
const reason = ref('');
const everywhere = ref(false);
const total = ref(null);

const siteList = computed(() => Object.entries(props.sites ?? {}));

const summary = computed(() => {
    if (!props.run) {
        return [];
    }

    return [...outcomes, { value: 'newly_broken', label: 'Newly broken' }].map(({ value, label }) => {
        const now = props.run.counts[value];
        const before = props.run.previous?.[value];
        const change = before === undefined ? null : now - before;

        return { value, label, now, change: change > 0 ? `+${change}` : change === null ? null : String(change) };
    });
});

const when = (iso) => new Date(iso).toLocaleString();

const fieldClass =
    'w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm ' +
    'focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500 ' +
    'dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100';

function visit(change) {
    const query = Object.entries({ ...props.filters, ...change })
        .filter(([, value]) => value)
        .map(([key, value]) => [key, value === true ? 1 : value]);

    router.get(props.urls.index, Object.fromEntries(query), { preserveScroll: true, preserveState: true });
}

// The button that was pressed is replaced, so focus moves to what replaced it
function ask(row) {
    open.value = row.id;
    reason.value = '';
    everywhere.value = false;
    nextTick(() => document.getElementById(`link-health-reason-${row.id}`)?.focus());
}

function cancel(row) {
    open.value = null;
    nextTick(() => document.getElementById(`link-health-ask-${row.id}`)?.focus());
}

function post(url, data = {}, done = () => {}) {
    busy.value = true;
    router.post(url, data, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: done,
        onFinish: () => (busy.value = false),
    });
}

// The form and the row's button are both gone afterwards, so focus moves to the total, which stays
const dismiss = (row) =>
    post(props.urls.dismiss, { id: row.id, scope: everywhere.value ? 'url' : 'occurrence', reason: reason.value }, () => {
        open.value = null;
        nextTick(() => total.value?.focus());
    });
</script>

<template>
    <Head title="Link Health" />

    <Header title="Link Health" icon="link">
        <Button v-if="filters.sections" text="All links" :href="urls.index" />
        <Button v-else text="Links to page sections" :href="urls.sections" />
        <Button text="Dismissals" :href="urls.dismissals" />
        <Button v-if="can.everywhere && !filters.sections" text="Scan now" :disabled="busy" @click="post(urls.scan)" />
    </Header>

    <Card v-if="!run" data-link-health-empty>
        <Text v-if="filters.sections" text="No scan for page sections has finished yet. The report shows here after the first one." />
        <Text v-else text="No full scan has finished yet. The report shows here after the first one." />
    </Card>

    <template v-else>
        <Panel heading="Last scan">
            <Card>
                <p class="text-sm" data-link-health-run>
                    Finished {{ when(run.completed_at) }}.
                    <template v-if="filters.sections">It checked only the links that name a section of a page, on every site.</template>
                    <template v-else>It checked every site and collection.</template>
                    <template v-if="run.previous">Each change is against the scan of the same kind before it.</template>
                </p>
                <p v-if="explanation" class="mt-2 text-sm" data-link-health-explanation>Section not found: {{ explanation }}</p>
                <dl class="mt-3 flex flex-wrap gap-6">
                    <div v-for="count in summary" :key="count.value" :data-count="count.value">
                        <dt class="text-xs text-gray-600 dark:text-gray-400">{{ count.label }}</dt>
                        <dd class="text-lg font-semibold">
                            {{ count.now }}
                            <span v-if="count.change !== null" class="text-xs font-normal">({{ count.change }})</span>
                        </dd>
                    </div>
                </dl>
            </Card>
        </Panel>

        <Panel heading="Links">
            <Card>
                <form class="mb-4 grid gap-3 md:grid-cols-5" aria-label="Filter the links" @submit.prevent>
                    <label class="text-sm">
                        Result
                        <select :class="fieldClass" name="outcome" :value="filters.outcome ?? ''" @change="visit({ outcome: $event.target.value })">
                            <option value="">All but dismissed</option>
                            <option v-for="one in outcomes" :key="one.value" :value="one.value">{{ one.label }}</option>
                        </select>
                    </label>
                    <label class="text-sm">
                        Kind of link
                        <select :class="fieldClass" name="kind" :value="filters.kind ?? ''" @change="visit({ kind: $event.target.value })">
                            <option value="">Every kind</option>
                            <option v-for="one in kinds" :key="one.value" :value="one.value">{{ one.label }}</option>
                        </select>
                    </label>
                    <label class="text-sm">
                        Site
                        <select :class="fieldClass" name="site" :value="filters.site ?? ''" @change="visit({ site: $event.target.value })">
                            <option value="">Every site</option>
                            <option v-for="[handle, name] in siteList" :key="handle" :value="handle">{{ name }}</option>
                        </select>
                    </label>
                    <label class="text-sm">
                        Collection
                        <select :class="fieldClass" name="collection" :value="filters.collection ?? ''" @change="visit({ collection: $event.target.value })">
                            <option value="">Every collection</option>
                            <option v-for="handle in collections" :key="handle" :value="handle">{{ handle }}</option>
                        </select>
                    </label>
                    <label class="flex items-end gap-2 pb-2 text-sm">
                        <input type="checkbox" name="newly_broken" :checked="filters.newly_broken" @change="visit({ newly_broken: $event.target.checked })" />
                        Newly broken only
                    </label>
                </form>

                <p ref="total" class="mb-2 text-sm" role="status" tabindex="-1" data-link-health-total>
                    {{ list.total === 1 ? '1 link' : `${list.total} links` }}
                </p>

                <div v-if="list.rows.length" class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr>
                                <th scope="col" class="p-2">Link</th>
                                <th scope="col" class="p-2">Result</th>
                                <th scope="col" class="p-2">Found in</th>
                                <th scope="col" class="p-2">Site</th>
                                <th scope="col" class="p-2"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in list.rows" :key="row.id" class="border-t border-gray-200 align-top dark:border-gray-700" data-link-health-row>
                                <td class="p-2 break-all">
                                    <code>{{ row.value }}</code>
                                    <p v-if="row.final_url" class="mt-1 text-xs">Now at <code>{{ row.final_url }}</code><template v-if="row.cosmetic_redirect">, which is the same address in another form</template></p>
                                    <p v-if="row.reason" class="mt-1 text-xs">{{ row.reason }}</p>
                                </td>
                                <td class="p-2">
                                    {{ states[row.outcome] ?? row.outcome }}<template v-if="row.status"> ({{ row.status }})</template>
                                    <Badge v-if="row.newly_broken" text="Newly broken" color="red" class="ms-1" />
                                    <p v-if="row.dismissal" class="mt-1 text-xs" data-link-health-dismissal>
                                        {{ row.dismissal.stands ? 'Dismissed' : 'Changed since it was dismissed' }}<template v-if="row.dismissal.by"> by {{ row.dismissal.by }}</template>, {{ when(row.dismissal.at) }}<template v-if="row.dismissal.reason">: {{ row.dismissal.reason }}</template>
                                    </p>
                                </td>
                                <td class="p-2">
                                    <a v-if="row.edit_url" :href="row.edit_url" class="underline">{{ row.title }}</a>
                                    <template v-else>{{ row.title }}</template>
                                    <p class="mt-1 text-xs">{{ row.container }}, <code>{{ row.location }}</code></p>
                                </td>
                                <td class="p-2">{{ row.site }}</td>
                                <td class="p-2">
                                    <template v-if="can.dismiss && !row.dismissal?.stands">
                                        <form v-if="open === row.id" class="space-y-2" @submit.prevent="dismiss(row)">
                                            <label class="block" :for="`link-health-reason-${row.id}`">Why is this acceptable? (optional)</label>
                                            <input :id="`link-health-reason-${row.id}`" v-model="reason" type="text" maxlength="1000" :class="fieldClass" />
                                            <label v-if="can.everywhere" class="flex items-center gap-2">
                                                <input v-model="everywhere" type="checkbox" />
                                                Everywhere this address appears
                                            </label>
                                            <p v-if="errors?.reason" role="alert" class="text-red-700 dark:text-red-400">{{ errors.reason }}</p>
                                            <div class="flex gap-2">
                                                <Button type="submit" size="sm" text="Dismiss" :disabled="busy" />
                                                <Button size="sm" text="Cancel" @click="cancel(row)" />
                                            </div>
                                        </form>
                                        <button v-else :id="`link-health-ask-${row.id}`" type="button" class="underline" @click="ask(row)">
                                            Dismiss<span class="sr-only"> {{ row.value }} in {{ row.title }}</span>
                                        </button>
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <nav v-if="list.pages > 1" class="mt-4 flex items-center gap-3" aria-label="Pages">
                    <Button text="Previous page" :disabled="list.page <= 1" @click="visit({ page: list.page - 1 })" />
                    <span class="text-sm" data-link-health-page>Page {{ list.page }} of {{ list.pages }}</span>
                    <Button text="Next page" :disabled="list.page >= list.pages" @click="visit({ page: list.page + 1 })" />
                </nav>
            </Card>
        </Panel>
    </template>
</template>
