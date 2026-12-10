<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';

const props = defineProps({
    modelValue: { type: String, default: '' },
    placeholder: { type: String, default: 'Select a member' },
    disabled: { type: Boolean, default: false },
    required: { type: Boolean, default: false },
    exclude: { type: String, default: '' },
    status: { type: String, default: '' },
    name: { type: String, default: '' },
    size: { type: String, default: 'md' },
    variant: { type: String, default: 'default' },
    withBankAccounts: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'change', 'member-selected']);

const page = usePage();
const base = computed(() => page.props.tenantBase ?? '');

const open = ref(false);
const query = ref('');
const active = ref(-1);
const loading = ref(false);
const root = ref(null);
const panel = ref(null);
const searchInput = ref(null);
const panelStyle = ref({});
const members = ref([]);
const selected = ref(null);
const debounceTimer = ref(null);

const isPlaceholder = computed(() => !selected.value);

const triggerClass = computed(() => {
    const sizes = {
        sm: 'min-h-9 rounded-xl px-3 py-2 text-sm',
        md: 'min-h-11 rounded-2xl px-4 py-2.5 text-sm',
    };
    const variants = {
        default: 'border border-slate-300 bg-white text-slate-900 shadow-sm',
        outline: 'border border-slate-300 bg-white text-slate-900 shadow-sm',
        dark: 'border-0 bg-white/10 text-white shadow-none',
    };

    return [
        'flex w-full items-center justify-between gap-3 text-left font-medium transition focus:outline-none',
        sizes[props.size] || sizes.md,
        variants[props.variant] || variants.default,
        props.disabled ? 'cursor-not-allowed opacity-60' : 'cursor-pointer',
        open.value && props.variant === 'dark' ? 'ring-2 ring-white/30' : '',
        open.value && props.variant !== 'dark' ? 'ring-2 ring-teal-800/20' : '',
        isPlaceholder.value && props.variant === 'dark' ? 'font-normal text-white/60' : '',
        isPlaceholder.value && props.variant !== 'dark' ? 'font-normal text-slate-400' : '',
    ];
});

const display = computed(() => {
    if (selected.value) {
        const extra = selected.value.membership_number ? ` · ${selected.value.membership_number}` : '';
        return selected.value.name + extra;
    }
    return props.placeholder;
});

const fetchMembers = async (searchQuery = '') => {
    loading.value = true;
    try {
        const params = new URLSearchParams();
        if (searchQuery) params.set('q', searchQuery);
        if (props.exclude) params.set('exclude', props.exclude);
        if (props.status) params.set('status', props.status);
        if (props.withBankAccounts) params.set('with_bank_accounts', '1');
        params.set('limit', '20');

        const response = await fetch(`${base.value}/members/search?${params.toString()}`, {
            headers: { 'Accept': 'application/json' },
        });
        const data = await response.json();
        members.value = data.members || [];
    } catch (e) {
        members.value = [];
    } finally {
        loading.value = false;
    }
};

const fetchSelected = async (uuid) => {
    if (!uuid) {
        selected.value = null;
        return;
    }
    try {
        const params = new URLSearchParams();
        params.set('uuid', uuid);
        if (props.withBankAccounts) params.set('with_bank_accounts', '1');

        const response = await fetch(`${base.value}/members/search?${params.toString()}`, {
            headers: { 'Accept': 'application/json' },
        });
        const data = await response.json();
        const found = (data.members || []).find(m => m.uuid === uuid);
        selected.value = found || null;
        if (found) emit('member-selected', found);
    } catch (e) {
        selected.value = null;
    }
};

watch(() => props.modelValue, async (uuid) => {
    if (!uuid) {
        selected.value = null;
    } else if (!selected.value || selected.value.uuid !== uuid) {
        await fetchSelected(uuid);
    }
}, { immediate: true });

watch(query, (q) => {
    if (debounceTimer.value) clearTimeout(debounceTimer.value);
    debounceTimer.value = setTimeout(() => {
        fetchMembers(q);
    }, 150);
});

const positionPanel = () => {
    if (!root.value) return;
    const rect = root.value.getBoundingClientRect();
    const width = Math.max(rect.width, 220);
    const maxHeight = 280;
    const gap = 6;
    const spaceBelow = window.innerHeight - rect.bottom - 12;
    const openUp = spaceBelow < 180 && rect.top > spaceBelow;

    panelStyle.value = {
        position: 'fixed',
        left: `${Math.min(rect.left, window.innerWidth - width - 8)}px`,
        width: `${width}px`,
        zIndex: 80,
        maxHeight: `${maxHeight}px`,
        ...(openUp
            ? { bottom: `${window.innerHeight - rect.top + gap}px` }
            : { top: `${rect.bottom + gap}px` }),
    };
};

const close = () => {
    open.value = false;
    query.value = '';
    active.value = -1;
};

const choose = (member) => {
    selected.value = member;
    emit('update:modelValue', member?.uuid || '');
    emit('member-selected', member);
    close();
    nextTick(() => emit('change', member?.uuid || ''));
};

const toggle = () => {
    if (props.disabled) return;
    open.value = !open.value;
};

let ignoreOutsideUntil = 0;
let ignoreScrollUntil = 0;

watch(open, async (isOpen) => {
    if (!isOpen) return;
    ignoreOutsideUntil = Date.now() + 50;
    ignoreScrollUntil = Date.now() + 400;
    await nextTick();
    positionPanel();
    fetchMembers('');
    searchInput.value?.focus({ preventScroll: true });
});

const onDocument = (event) => {
    if (!open.value || Date.now() < ignoreOutsideUntil) return;
    const target = event.target;
    if (root.value?.contains(target) || panel.value?.contains(target)) return;
    close();
};

const onKey = (event) => {
    if (!open.value) {
        if ((event.key === 'Enter' || event.key === ' ' || event.key === 'ArrowDown') && root.value?.contains(event.target)) {
            event.preventDefault();
            open.value = true;
        }
        return;
    }

    if (event.key === 'Escape') {
        event.preventDefault();
        close();
        return;
    }

    if (event.key === 'ArrowDown') {
        event.preventDefault();
        active.value = Math.min(members.value.length - 1, active.value + 1);
        return;
    }

    if (event.key === 'ArrowUp') {
        event.preventDefault();
        active.value = Math.max(0, active.value - 1);
        return;
    }

    if (event.key === 'Enter') {
        event.preventDefault();
        const member = members.value[active.value];
        if (member) choose(member);
    }
};

const onScroll = (event) => {
    if (!open.value || Date.now() < ignoreScrollUntil) return;
    if (panel.value?.contains(event.target)) return;
    close();
};

const onTriggerPointerDown = (event) => {
    if (props.disabled) return;
    event.preventDefault();
    event.stopPropagation();
    toggle();
};

onMounted(() => {
    document.addEventListener('pointerdown', onDocument);
    document.addEventListener('keydown', onKey);
    window.addEventListener('resize', close);
    window.addEventListener('scroll', onScroll, true);
});

onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', onDocument);
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('resize', close);
    window.removeEventListener('scroll', onScroll, true);
    if (debounceTimer.value) clearTimeout(debounceTimer.value);
});
</script>

<template>
    <div ref="root" class="relative w-full min-w-0">
        <button
            type="button"
            :class="triggerClass"
            :disabled="disabled"
            :aria-expanded="open"
            aria-haspopup="listbox"
            @pointerdown="onTriggerPointerDown"
        >
            <span class="min-w-0 flex-1 truncate">{{ display }}</span>
            <svg class="h-4 w-4 shrink-0 opacity-60" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
            </svg>
        </button>
        <input type="hidden" :name="name" :value="modelValue" :required="required" />
        <Teleport to="body">
            <div
                v-if="open"
                ref="panel"
                class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl shadow-slate-900/10"
                :class="variant === 'dark' ? 'border-white/10 bg-[#0d2c2a] text-white' : ''"
                :style="panelStyle"
                role="listbox"
            >
                <div class="border-b border-slate-100 p-2" :class="variant === 'dark' ? 'border-white/10' : ''">
                    <input
                        ref="searchInput"
                        v-model="query"
                        type="search"
                        placeholder="Search members..."
                        class="w-full rounded-xl border-0 bg-slate-50 px-3 py-2 text-sm text-slate-900 outline-none"
                        :class="variant === 'dark' ? 'bg-white/10 text-white placeholder:text-white/50' : ''"
                        @keydown.stop
                    >
                </div>
                <div class="max-h-64 overflow-y-auto py-1">
                    <div v-if="loading" class="px-3 py-3 text-sm text-slate-400">
                        Searching...
                    </div>
                    <template v-else>
                        <button
                            v-if="!required && !query"
                            type="button"
                            class="flex w-full items-center justify-between px-3 py-2 text-left text-sm"
                            :class="!modelValue ? 'bg-teal-50 font-medium text-teal-900' : 'text-slate-400 hover:bg-slate-50'"
                            role="option"
                            @click="choose(null)"
                        >
                            {{ placeholder }}
                        </button>
                        <p v-if="!members.length && query" class="px-3 py-3 text-sm text-slate-400">No members found</p>
                        <button
                            v-for="(member, index) in members"
                            :key="member.uuid"
                            type="button"
                            class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm"
                            :class="[
                                member.uuid === modelValue
                                    ? (variant === 'dark' ? 'bg-white/10 font-medium text-white' : 'bg-teal-50 font-medium text-teal-950')
                                    : (variant === 'dark' ? 'text-teal-50 hover:bg-white/5' : 'text-slate-800 hover:bg-slate-50'),
                                index === active ? (variant === 'dark' ? 'bg-white/10' : 'bg-slate-50') : '',
                            ]"
                            role="option"
                            :aria-selected="member.uuid === modelValue"
                            @click="choose(member)"
                            @mouseenter="active = index"
                        >
                            <span class="min-w-0">
                                <span class="block truncate">{{ member.name }}</span>
                                <span class="block text-xs text-slate-500">{{ member.membership_number }}</span>
                            </span>
                            <svg
                                v-if="member.uuid === modelValue"
                                class="h-4 w-4 shrink-0 text-teal-800"
                                :class="variant === 'dark' ? 'text-[#d4b06a]' : ''"
                                viewBox="0 0 20 20"
                                fill="currentColor"
                            >
                                <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clip-rule="evenodd" />
                            </svg>
                        </button>
                    </template>
                </div>
            </div>
        </Teleport>
    </div>
</template>
