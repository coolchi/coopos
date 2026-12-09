<script setup>
import PageHeader from '../../../Components/PageHeader.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppButton from '../../../Components/AppButton.vue';
import FormField from '../../../Components/FormField.vue';
import Modal from '../../../Components/Modal.vue';
import ConfirmModal from '../../../Components/ConfirmModal.vue';
import EmptyState from '../../../Components/EmptyState.vue';
import Pagination from '../../../Components/Pagination.vue';
import StatusBadge from '../../../Components/StatusBadge.vue';
import { computed, ref, watch } from 'vue';
import { useForm, usePage, router } from '@inertiajs/vue3';
import { useCan } from '../../../composables/useCan';

const props = defineProps({
    year: Number,
    as_of: String,
    locked: Boolean,
    locked_at: String,
    locked_by: String,
    can_lock: Boolean,
    can_unlock: Boolean,
    batches: Object,
    products: Array,
});

const page = usePage();
const { can } = useCan();
const base = page.props.tenantBase ?? `/${page.props.tenant.slug}`;
const loanBase = `${base}/loan`;

const importOpen = ref(false);
const unlockOpen = ref(false);
const lockConfirmOpen = ref(false);
const reverseTarget = ref(null);
const importErrors = ref([]);

const dragOver = ref(false);
const fileInput = ref(null);

const form = useForm({
    file: null,
    opening_date: props.as_of || '',
});

const unlockForm = useForm({
    access_code: '',
});

const fileName = computed(() => form.file?.name || '');
const fileSize = computed(() => {
    if (!form.file) {
        return '';
    }
    const kb = form.file.size / 1024;
    return kb < 1024 ? `${kb.toFixed(0)} KB` : `${(kb / 1024).toFixed(1)} MB`;
});

const requiredColumns = [
    { key: 'membership_number', note: 'e.g. M00123' },
    { key: 'product', note: 'Product name, e.g. Murabaha Loan' },
    { key: 'outstanding_amount', note: 'In kobo, e.g. 50000000 for ₦500,000' },
];

const optionalColumns = [
    { key: 'original_principal', note: 'Original amount in kobo' },
    { key: 'tenure_months', note: 'Total tenure, e.g. 12' },
    { key: 'remaining_months', note: 'Months left, e.g. 6' },
    { key: 'start_date', note: 'YYYY-MM-DD' },
    { key: 'guarantor_1', note: 'Guarantor member number' },
    { key: 'guarantor_2', note: 'Guarantor member number' },
    { key: 'guarantor_3', note: 'Guarantor member number' },
    { key: 'guarantor_4', note: 'Guarantor member number' },
];

watch(() => page.props.flash?.import_errors, (rows) => {
    if (Array.isArray(rows) && rows.length) {
        importErrors.value = rows;
        importOpen.value = true;
    }
});

const openImport = () => {
    importErrors.value = [];
    form.clearErrors();
    form.reset();
    form.file = null;
    form.opening_date = props.as_of || '';
    if (fileInput.value) {
        fileInput.value.value = '';
    }
    importOpen.value = true;
};

const closeImport = () => {
    importOpen.value = false;
};

const pickFile = (file) => {
    if (!file) {
        return;
    }
    const name = file.name.toLowerCase();
    if (!name.endsWith('.csv') && file.type !== 'text/csv' && file.type !== 'text/plain') {
        importErrors.value = ['Please choose a .csv file.'];
        return;
    }
    form.file = file;
    importErrors.value = [];
    form.clearErrors();
};

const onDrop = (event) => {
    dragOver.value = false;
    pickFile(event.dataTransfer?.files?.[0]);
};

const clearFile = () => {
    form.file = null;
    if (fileInput.value) {
        fileInput.value.value = '';
    }
};

const submitImport = () => {
    if (!form.file) {
        return;
    }
    form.post(`${loanBase}/opening-balances`, {
        forceFormData: true,
        onSuccess: (pageResult) => {
            const failed = pageResult.props.flash?.import_errors || [];
            if (failed.length) {
                importErrors.value = failed;
                form.file = null;
                if (fileInput.value) {
                    fileInput.value.value = '';
                }
                return;
            }
            closeImport();
            form.reset();
            form.file = null;
        },
    });
};

const confirmLock = () => {
    router.post(`${loanBase}/opening-balances/lock`, {}, {
        onFinish: () => {
            lockConfirmOpen.value = false;
        },
    });
};

const submitUnlock = () => {
    unlockForm.post(`${loanBase}/opening-balances/unlock`, {
        onSuccess: () => {
            unlockOpen.value = false;
            unlockForm.reset();
        },
    });
};

const openUnlock = () => {
    unlockForm.reset();
    unlockForm.clearErrors();
    unlockOpen.value = true;
};

const openReverse = (batch) => {
    reverseTarget.value = batch;
};

const confirmReverse = () => {
    if (!reverseTarget.value) {
        return;
    }
    router.post(`${loanBase}/opening-balances/${reverseTarget.value.uuid}/reverse`, {}, {
        onFinish: () => {
            reverseTarget.value = null;
        },
    });
};

const input = 'w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm font-medium text-slate-900 shadow-sm placeholder:font-normal placeholder:text-slate-400 focus:border-teal-800 focus:outline-none focus:ring-2 focus:ring-teal-800/20';
</script>

<template>
    <Head title="Financing Opening Balances" />
    <PageHeader eyebrow="Lending" title="Financing Opening Balances">
        <template #actions>
            <AppButton :href="`${loanBase}`" variant="secondary">Back to Loans</AppButton>
            <AppButton
                v-if="can_unlock"
                type="button"
                variant="secondary"
                @click="openUnlock"
            >Unlock</AppButton>
            <AppButton
                v-if="can_lock && !locked"
                type="button"
                variant="secondary"
                @click="lockConfirmOpen = true"
            >Lock</AppButton>
            <AppButton
                v-if="!locked && can('islamic.manage')"
                type="button"
                variant="gold"
                @click="openImport"
            >Import CSV</AppButton>
        </template>
    </PageHeader>

    <div v-if="locked" class="mt-6 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4">
        <div class="flex items-start gap-3">
            <svg class="h-5 w-5 shrink-0 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
            </svg>
            <div>
                <p class="font-medium text-amber-900">Opening balances are locked</p>
                <p class="mt-1 text-sm text-amber-700">
                    Locked {{ locked_at }}<span v-if="locked_by"> by {{ locked_by }}</span>.
                    <span v-if="can_unlock">Unlock with the access code if corrections are needed.</span>
                </p>
            </div>
        </div>
    </div>

    <div class="mt-6 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-black/5">
        <h3 class="text-sm font-semibold text-slate-900">About financing opening balances</h3>
        <p class="mt-2 text-sm text-slate-600">
            Use this feature to bring in outstanding Islamic financing facilities (Murabaha and Qard Hasan)
            from your previous system. These are part-repaid loans that members owe as of your go-live date.
        </p>
        <p class="mt-2 text-sm text-slate-600">
            <strong>Accounting:</strong> Imported facilities are recorded against the Opening Balance Equity
            account (3010) rather than posting new disbursements. This avoids double-counting cash that was
            already disbursed in your previous system.
        </p>
    </div>

    <AppCard class="mt-6" :padded="false">
        <div class="flex items-center justify-between gap-3 px-5 py-4">
            <h3 class="text-sm font-semibold text-slate-900">Import batches</h3>
            <span class="text-xs text-slate-500">{{ batches.total ?? 0 }} total</span>
        </div>

        <EmptyState
            v-if="!batches.data?.length"
            icon="loans"
            title="No imports yet"
            body="Import a CSV file to bring in outstanding financing facilities from your previous system."
        >
            <AppButton
                v-if="!locked && can('islamic.manage')"
                type="button"
                variant="gold"
                @click="openImport"
            >Import CSV</AppButton>
        </EmptyState>

        <table v-else class="w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-5 py-3">Date</th>
                    <th class="px-5 py-3">Filename</th>
                    <th class="px-5 py-3">Murabaha</th>
                    <th class="px-5 py-3">Qard Hasan</th>
                    <th class="px-5 py-3">Total</th>
                    <th class="px-5 py-3">Outstanding</th>
                    <th class="px-5 py-3">Imported by</th>
                    <th class="px-5 py-3">Status</th>
                    <th class="px-5 py-3"></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="batch in batches.data" :key="batch.uuid" class="border-t border-slate-100">
                    <td class="px-5 py-4 tabular-nums">{{ batch.opening_date }}</td>
                    <td class="px-5 py-4 max-w-[200px] truncate">{{ batch.filename || '—' }}</td>
                    <td class="px-5 py-4 tabular-nums">{{ batch.murabaha_count }}</td>
                    <td class="px-5 py-4 tabular-nums">{{ batch.qard_hasan_count }}</td>
                    <td class="px-5 py-4 tabular-nums font-medium">{{ batch.total_count }}</td>
                    <td class="px-5 py-4 tabular-nums">{{ batch.total_outstanding }}</td>
                    <td class="px-5 py-4">{{ batch.created_by || '—' }}</td>
                    <td class="px-5 py-4">
                        <StatusBadge :value="batch.is_reversed ? 'reversed' : 'active'" />
                    </td>
                    <td class="px-5 py-4 text-right">
                        <button
                            v-if="!batch.is_reversed && !locked && can('islamic.manage')"
                            type="button"
                            class="text-sm font-medium text-rose-600 hover:text-rose-700"
                            @click="openReverse(batch)"
                        >Undo</button>
                        <span v-else-if="batch.is_reversed" class="text-xs text-slate-400">
                            Reversed {{ batch.reversed_at }}
                        </span>
                    </td>
                </tr>
            </tbody>
        </table>

        <template #footer v-if="batches.links?.length > 3">
            <Pagination :links="batches.links" :from="batches.from" :to="batches.to" :total="batches.total" />
        </template>
    </AppCard>

    <Modal
        :show="importOpen"
        title="Import financing opening balances"
        subtitle="Bring in outstanding Murabaha and Qard Hasan facilities from your previous system."
        wide
        @close="closeImport"
    >
        <form class="space-y-5" @submit.prevent="submitImport">
            <section class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-slate-900">CSV format</h3>
                        <p class="mt-1 text-sm text-slate-600">First row must be column headers. Empty rows are skipped.</p>
                    </div>
                    <a
                        :href="`${loanBase}/opening-balances/template`"
                        class="inline-flex items-center gap-1.5 rounded-full border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-800 hover:bg-slate-50"
                    >
                        <svg class="h-4 w-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3" />
                        </svg>
                        Download template
                    </a>
                </div>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Required</p>
                        <ul class="mt-2 space-y-1.5">
                            <li v-for="col in requiredColumns" :key="col.key" class="flex gap-2 text-sm text-slate-800">
                                <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs text-teal-900 ring-1 ring-slate-200">{{ col.key }}</code>
                                <span class="text-slate-600">{{ col.note }}</span>
                            </li>
                        </ul>
                    </div>
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Optional</p>
                        <ul class="mt-2 space-y-1.5">
                            <li v-for="col in optionalColumns" :key="col.key" class="flex gap-2 text-sm text-slate-800">
                                <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs text-slate-700 ring-1 ring-slate-200">{{ col.key }}</code>
                                <span class="text-slate-600">{{ col.note }}</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

            <div class="grid gap-4 sm:grid-cols-2">
                <FormField label="Opening date" :error="form.errors.opening_date">
                    <input v-model="form.opening_date" type="date" :class="input" required>
                </FormField>
            </div>

            <FormField label="CSV file" :error="form.errors.file">
                <div
                    class="relative rounded-2xl border border-dashed px-4 py-8 text-center transition"
                    :class="dragOver
                        ? 'border-teal-700 bg-teal-50/60'
                        : form.file
                            ? 'border-slate-300 bg-white'
                            : 'border-slate-300 bg-slate-50 hover:border-slate-400'"
                    @dragenter.prevent="dragOver = true"
                    @dragover.prevent="dragOver = true"
                    @dragleave.prevent="dragOver = false"
                    @drop.prevent="onDrop"
                >
                    <input
                        v-if="!form.file"
                        ref="fileInput"
                        type="file"
                        accept=".csv,text/csv,text/plain"
                        class="absolute inset-0 cursor-pointer opacity-0"
                        @change="pickFile($event.target.files?.[0])"
                    >
                    <template v-if="!form.file">
                        <p class="text-sm font-medium text-slate-900">Drop your CSV here, or click to browse</p>
                        <p class="mt-1 text-xs text-slate-500">Up to 2 MB &middot; .csv only</p>
                    </template>
                    <div v-else class="flex items-center justify-center gap-3">
                        <div class="min-w-0 text-left">
                            <p class="truncate text-sm font-medium text-slate-900">{{ fileName }}</p>
                            <p class="text-xs text-slate-500">{{ fileSize }}</p>
                        </div>
                        <button
                            type="button"
                            class="rounded-full px-3 py-1 text-sm font-medium text-slate-700 hover:bg-slate-100"
                            @click.prevent="clearFile"
                        >
                            Remove
                        </button>
                    </div>
                </div>
            </FormField>

            <div v-if="importErrors.length" class="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3">
                <p class="text-sm font-semibold text-rose-900">
                    {{ importErrors.length === 1 ? '1 row could not be imported' : `${importErrors.length} rows could not be imported` }}
                </p>
                <ul class="mt-2 max-h-36 space-y-1 overflow-y-auto text-sm text-rose-800">
                    <li v-for="(err, i) in importErrors.slice(0, 20)" :key="i">{{ err }}</li>
                </ul>
                <p v-if="importErrors.length > 20" class="mt-2 text-xs text-rose-700">Showing first 20 errors.</p>
            </div>

            <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <AppButton type="button" variant="secondary" @click="closeImport">Cancel</AppButton>
                <AppButton type="submit" variant="gold" :disabled="form.processing || !form.file">
                    {{ form.processing ? 'Importing...' : 'Import facilities' }}
                </AppButton>
            </div>
        </form>
    </Modal>

    <Modal
        :show="unlockOpen"
        title="Unlock financing opening balances"
        subtitle="Enter the transaction access code to allow corrections."
        @close="unlockOpen = false"
    >
        <form class="space-y-4" @submit.prevent="submitUnlock">
            <FormField label="Access code" :error="unlockForm.errors.access_code">
                <input
                    v-model="unlockForm.access_code"
                    type="password"
                    :class="input"
                    placeholder="Enter access code"
                    required
                >
            </FormField>
            <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <AppButton type="button" variant="secondary" @click="unlockOpen = false">Cancel</AppButton>
                <AppButton type="submit" variant="gold" :disabled="unlockForm.processing">
                    {{ unlockForm.processing ? 'Unlocking...' : 'Unlock' }}
                </AppButton>
            </div>
        </form>
    </Modal>

    <ConfirmModal
        :show="lockConfirmOpen"
        title="Lock financing opening balances?"
        message="Once locked, no more imports can be made without an access code. Lock after you've verified all opening balances are correct."
        confirm-label="Lock"
        @close="lockConfirmOpen = false"
        @confirm="confirmLock"
    />

    <ConfirmModal
        :show="Boolean(reverseTarget)"
        title="Undo this import batch?"
        :message="reverseTarget
            ? `This will reverse all ${reverseTarget.total_count} facilities from this batch. The accounting entries will be reversed and the facilities will be marked as rejected. This cannot be undone.`
            : ''"
        confirm-label="Undo import"
        variant="danger"
        @close="reverseTarget = null"
        @confirm="confirmReverse"
    />
</template>
