<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Check,
} from 'lucide-vue-next';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type ZiinaAccountProp = {
    id: number;
    account_name: string;
    is_test_mode: boolean;
    has_webhook: boolean;
    has_api_key: boolean;
    is_active: boolean;
    prefix: string | null;
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Ziina Accounts', href: '/admin/ziina-accounts' },
            { title: 'Edit account', href: '#' },
        ],
    },
});

const props = defineProps<{ ziinaAccount: ZiinaAccountProp }>();

const form = useForm({
    _method: 'PUT',
    account_name: props.ziinaAccount.account_name,
    is_test_mode: props.ziinaAccount.is_test_mode,
    api_key: '',
    prefix: props.ziinaAccount.prefix ?? '',
});

function submit() {
    form.post(`/admin/ziina-accounts/${props.ziinaAccount.id}`);
}
</script>

<template>
    <Head :title="`Edit ${ziinaAccount.account_name}`" />

    <div class="p-6">
        <div class="mb-6">
            <Button variant="ghost" size="sm" as-child class="-ml-2">
                <Link href="/admin/ziina-accounts">
                    <ArrowLeft class="mr-1 size-4" />
                    Back to accounts
                </Link>
            </Button>
        </div>

        <Card>
            <CardHeader>
                <CardTitle>Edit Ziina account</CardTitle>
                <CardDescription>
                    The current API key is not shown. A new key means the webhook
                    must be registered again.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <p v-if="!ziinaAccount.has_webhook" class="mb-4 text-sm text-amber-600 dark:text-amber-400">
                    No webhook registered. Run php artisan ziina:register-webhook {{ ziinaAccount.id }} --url=https://your-domain
                </p>
                <form
                    id="edit-account-form"
                    class="space-y-4"
                    @submit.prevent="submit"
                >
                    <div class="grid gap-2">
                        <Label for="account_name">Account name</Label>
                        <Input
                            id="account_name"
                            v-model="form.account_name"
                            type="text"
                            placeholder="e.g. Acme Corp Live"
                            required
                        />
                        <p class="text-xs text-muted-foreground">
                            A label to identify this account in the admin panel.
                        </p>
                        <InputError :message="form.errors.account_name" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="prefix">Reference Prefix</Label>
                        <Input
                            id="prefix"
                            v-model="form.prefix"
                            type="text"
                            placeholder="e.g. SPZN"
                            maxlength="10"
                            style="text-transform: uppercase"
                            @input="
                                form.prefix = (
                                    form.prefix as string
                                ).toUpperCase()
                            "
                        />
                        <p class="text-xs text-muted-foreground">
                            Optional. Uppercase letters and digits only, max 10
                            chars. Used in payment reference codes (e.g.
                            SPZN-001254).
                        </p>
                        <InputError :message="form.errors.prefix" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="is_test_mode">Mode</Label>
                        <select
                            id="is_test_mode"
                            v-model="form.is_test_mode"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm shadow-xs"
                        >
                            <option :value="true">Test (no real money)</option>
                            <option :value="false">Real payments</option>
                        </select>
                        <p v-if="form.is_test_mode" class="text-xs font-medium text-amber-600 dark:text-amber-400">
                            Test mode: a test card marks a payment as paid in PayHub without taking any money.
                        </p>
                        <InputError :message="form.errors.is_test_mode" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="api_key">API key</Label>
                        <div
                            class="flex h-9 items-center rounded-md border border-input bg-muted/30 px-3 font-mono text-sm tracking-widest text-muted-foreground"
                        >
                            ••••••••••••••••••••
                        </div>
                        <Input
                            id="api_key"
                            v-model="form.api_key"
                            type="password"
                            placeholder="Paste new key to replace"
                            autocomplete="new-password"
                        />
                        <p class="text-xs text-muted-foreground">
                            Leave blank to keep the current key. Paste a new
                            value to replace it.
                        </p>
                        <InputError :message="form.errors.api_key" />
                    </div>
                </form>
            </CardContent>
            <CardFooter class="flex justify-end">
                <Button
                    type="submit"
                    form="edit-account-form"
                    :disabled="form.processing"
                >
                    <Check class="mr-1 size-4" />
                    Save changes
                </Button>
            </CardFooter>
        </Card>
    </div>
</template>
