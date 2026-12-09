<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Building2 } from '@lucide/vue';
import { computed } from 'vue';
import { switchMethod as switchBranch } from '@/routes/branches';

type BranchContext = {
    current: { id: number; code: string; name: string } | null;
    can_switch: boolean;
    branches: Array<{ id: number; code: string; name: string }>;
};

const page = usePage();
const context = computed(
    () => (page.props.branch_context as BranchContext | null) ?? null,
);

const switchTo = (event: Event) => {
    const branchId = Number((event.target as HTMLSelectElement).value);

    if (!branchId || branchId === context.value?.current?.id) {
        return;
    }

    router.patch(
        switchBranch().url,
        { branch_id: branchId },
        { preserveScroll: true },
    );
};
</script>

<template>
    <div
        v-if="context?.current"
        class="flex h-10 max-w-52 items-center gap-2 rounded-xl border border-border/70 bg-card px-3 text-xs shadow-sm"
    >
        <Building2 class="size-4 shrink-0 text-primary" />
        <select
            v-if="context.can_switch && context.branches.length > 1"
            class="min-w-0 flex-1 cursor-pointer truncate bg-transparent text-xs font-semibold outline-none"
            :value="context.current.id"
            aria-label="انتخاب شعبه"
            @change="switchTo"
        >
            <option
                v-for="branch in context.branches"
                :key="branch.id"
                :value="branch.id"
            >
                {{ branch.name }} ({{ branch.code }})
            </option>
        </select>
        <span v-else class="truncate font-semibold">
            {{ context.current.name }}
        </span>
    </div>
</template>
