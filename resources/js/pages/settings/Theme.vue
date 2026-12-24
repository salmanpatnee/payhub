<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { ExternalLink } from 'lucide-vue-next';
import { ref } from 'vue';
import ThemeController from '@/actions/App/Http/Controllers/Settings/ThemeController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { withBase } from '@/lib/basePath';
import { edit, preview } from '@/routes/theme';

const props = defineProps<{
    themes: { value: string; label: string; description: string }[];
    current: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Theme settings', href: edit() }],
    },
});

const selected = ref(props.current);
</script>

<template>
    <Head title="Theme settings" />

    <h1 class="sr-only">Theme settings</h1>

    <Form
        v-bind="ThemeController.update.form()"
        class="space-y-6"
        :options="{ preserveScroll: true }"
        v-slot="{ errors, processing }"
    >
        <Heading
            variant="small"
            title="Theme"
            description="The look of this site's login, payment and error pages. Payment pages keep each brand's own colors and logo."
        />

        <fieldset class="grid gap-5 sm:grid-cols-2">
            <legend class="sr-only">Choose a theme</legend>
            <div
                v-for="theme in themes"
                :key="theme.value"
                class="flex flex-col overflow-hidden rounded-lg border has-checked:border-primary has-checked:ring-1 has-checked:ring-primary has-focus-visible:ring-2 has-focus-visible:ring-ring"
            >
                <label class="flex-1 cursor-pointer">
                    <img
                        :src="withBase(`/images/themes/${theme.value}.webp`)"
                        :alt="`Payment page in the ${theme.label} theme`"
                        width="640"
                        height="440"
                        loading="lazy"
                        class="aspect-[16/11] w-full border-b bg-muted object-cover object-top"
                    />
                    <span class="flex items-start gap-3 p-4">
                        <input
                            v-model="selected"
                            type="radio"
                            name="theme"
                            :value="theme.value"
                            class="mt-1 accent-primary"
                        />
                        <span class="space-y-1">
                            <span
                                class="flex items-center gap-2 text-sm font-medium"
                            >
                                {{ theme.label }}
                                <Badge
                                    v-if="theme.value === current"
                                    variant="secondary"
                                    >In use</Badge
                                >
                            </span>
                            <span class="block text-sm text-muted-foreground">{{
                                theme.description
                            }}</span>
                        </span>
                    </span>
                </label>
                <a
                    :href="
                        withBase(
                            preview.url({ theme: theme.value, page: 'login' }),
                        )
                    "
                    target="_blank"
                    rel="noopener"
                    class="inline-flex items-center gap-1.5 px-4 pb-4 text-sm underline-offset-4 hover:underline"
                >
                    <ExternalLink class="size-3.5" aria-hidden="true" />
                    Preview
                    <span class="sr-only"
                        >{{ theme.label }} (opens a new tab)</span
                    >
                </a>
            </div>
        </fieldset>

        <InputError :message="errors.theme" />

        <Button
            :disabled="processing || selected === current"
            data-test="update-theme-button"
            >Save theme</Button
        >
    </Form>
</template>
