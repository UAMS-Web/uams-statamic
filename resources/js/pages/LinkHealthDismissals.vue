<script setup>
import { ref } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import { Button, Card, Header, Text } from '@statamic/cms/ui';
import { states } from './link-health.js';

/**
 * The link findings someone accepted, with who did and why (UAMS-Web/uams-statamic#174).
 *
 * What a person wrote and every address is put in a template, which escapes it.
 */
const props = defineProps(['list', 'can', 'urls']);

const busy = ref(false);
const when = (iso) => new Date(iso).toLocaleString();
const visit = (page) => router.get(props.urls.index, { page }, { preserveScroll: true, preserveState: true });

function revoke(row) {
    busy.value = true;
    router.post(props.urls.revoke, { id: row.id }, { preserveScroll: true, onFinish: () => (busy.value = false) });
}
</script>

<template>
    <Head title="Dismissed links" />

    <Header title="Dismissed links" icon="link">
        <Button text="Link Health" :href="urls.report" />
    </Header>

    <Text text="A dismissed link stays out of the report until its result changes or its dismissal is withdrawn." />

    <Card class="mt-4">
        <Text v-if="!list.rows.length" text="No link is dismissed." />

        <div v-else class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr>
                        <th scope="col" class="p-2">Link</th>
                        <th scope="col" class="p-2">Accepted result</th>
                        <th scope="col" class="p-2">Where</th>
                        <th scope="col" class="p-2">Dismissed by</th>
                        <th scope="col" class="p-2">Reason</th>
                        <th v-if="can.revoke" scope="col" class="p-2"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in list.rows" :key="row.id" class="border-t border-gray-200 align-top dark:border-gray-700" data-link-health-dismissed>
                        <td class="p-2 break-all"><code>{{ row.value }}</code></td>
                        <td class="p-2">
                            {{ states[row.outcome] ?? row.outcome }}<template v-if="row.status"> ({{ row.status }})</template>
                            <p v-if="row.final_url" class="mt-1 text-xs break-all">To <code>{{ row.final_url }}</code></p>
                        </td>
                        <td class="p-2 break-all">
                            <template v-if="row.everywhere">Everywhere the address appears</template>
                            <code v-else>{{ row.place }}</code>
                        </td>
                        <td class="p-2">{{ row.by }}, {{ when(row.at) }}</td>
                        <td class="p-2">{{ row.reason }}</td>
                        <td v-if="can.revoke" class="p-2">
                            <button type="button" class="underline" :disabled="busy" @click="revoke(row)">
                                Withdraw<span class="sr-only"> the dismissal of {{ row.value }}</span>
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav v-if="list.pages > 1" class="mt-4 flex items-center gap-3" aria-label="Pages">
            <Button text="Previous page" :disabled="list.page <= 1" @click="visit(list.page - 1)" />
            <span class="text-sm">Page {{ list.page }} of {{ list.pages }}</span>
            <Button text="Next page" :disabled="list.page >= list.pages" @click="visit(list.page + 1)" />
        </nav>
    </Card>
</template>
