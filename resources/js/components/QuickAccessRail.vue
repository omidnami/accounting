<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { LogOut } from '@lucide/vue';
import { computed } from 'vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useQuickActions } from '@/composables/useQuickActions';
import { useInitials } from '@/composables/useInitials';
import { logout } from '@/routes';
import { edit as editProfile } from '@/routes/profile';

const page = usePage();
const user = computed(() => page.props.auth.user);
const { getInitials } = useInitials();
const quickActions = useQuickActions();
</script>

<template>
    <aside
        class="sticky top-16 hidden h-[calc(100svh-4rem)] w-21 shrink-0 flex-col self-start overflow-y-auto border-e border-border/70 bg-card/35 py-3 lg:flex print:hidden"
        aria-label="دسترسی سریع"
    >
        <div class="mb-2 px-2 text-center">
            <span class="text-[9px] font-semibold text-muted-foreground">
                دسترسی سریع
            </span>
        </div>
        <nav class="flex flex-col items-center gap-1.5 px-2">
            <Link
                v-for="action in quickActions"
                :key="action.title"
                :href="action.href"
                :title="action.title"
                class="group flex w-full flex-col items-center gap-1 rounded-xl px-1 py-1.5 text-center transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
            >
                <span
                    class="relative grid size-9 shrink-0 place-items-center rounded-xl"
                    :class="action.iconClass"
                >
                    <component :is="action.icon" class="size-4" />
                    <span
                        v-if="action.badgeIcon"
                        class="absolute -bottom-1 -left-1 grid size-3.5 place-items-center rounded-full border-2 border-background bg-background text-foreground"
                    >
                        <component :is="action.badgeIcon" class="size-2.5" />
                    </span>
                </span>
                <span
                    class="max-w-full truncate text-[9px] leading-4 font-medium text-muted-foreground transition-colors group-hover:text-foreground"
                >
                    {{ action.title }}
                </span>
            </Link>
        </nav>

        <div class="mt-auto border-t border-border/60 px-2 pt-3 pb-1">
            <Link
                :href="editProfile()"
                class="mx-auto flex w-fit rounded-full ring-offset-2 ring-offset-background transition-shadow hover:ring-2 hover:ring-primary/40 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                title="پروفایل من"
                aria-label="پروفایل من"
            >
                <Avatar class="size-9 overflow-hidden rounded-full">
                    <AvatarImage
                        v-if="user.avatar"
                        :src="user.avatar"
                        :alt="user.name"
                    />
                    <AvatarFallback
                        class="rounded-full bg-primary/10 text-[11px] font-black text-primary"
                    >
                        {{ getInitials(user.name) }}
                    </AvatarFallback>
                </Avatar>
            </Link>
            <p
                class="mt-2 truncate text-center text-[9px] leading-4 font-semibold text-muted-foreground"
                :title="user.name"
            >
                {{ user.name }}
            </p>
            <Link
                :href="logout.url()"
                method="post"
                as="button"
                class="mx-auto mt-1 flex w-fit items-center gap-1 rounded-lg px-2 py-1 text-[9px] text-muted-foreground transition-colors hover:bg-destructive/10 hover:text-destructive"
                title="خروج از حساب"
                @click="router.flushAll()"
            >
                <LogOut class="size-3" />
                خروج
            </Link>
        </div>
    </aside>
</template>
