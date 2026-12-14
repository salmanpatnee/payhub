<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    CheckCircle2,
    Loader2,
    Plus,
    XCircle,
    Zap,
} from 'lucide-vue-next';
import { ref } from 'vue';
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

defineProps<{ defaultPaymentLink: string }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Paddle Accounts', href: '/admin/paddle-accounts' },
            { title: 'Add account', href: '#' },
        ],
    },
});

const form = useForm({
    account_name: '',
    prefix: '',
    environment: 'sandbox',
    api_key: '',
    client_token: '',
    product_id: '',
    webhook_secret: '',
});

const testStatus = ref<'idle' | 'testing' | 'ok' | 'fail'>('idle');
const testMessage = ref('');

function testConnection() {
    testStatus.value = 'testing';
    testMessage.value = '';
    router.post(
        '/admin/paddle-accounts/test-connection',
        {
            api_key: form.api_key,
            environment: form.environment,
            client_token: form.client_token,
            product_id: form.product_id,
        },
        {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                testStatus.value = 'ok';
                testMessage.value = 'Connected successfully.';
            },
            onError: (errors) => {
                const e = errors as Record<string, string>;
                testStatus.value = 'fail';
                testMessage.value =
                    e.paddle_api ??
                    e.api_key ??
                    e.product_id ??
                    'Connection test failed.';
            },
        },
    );
}

function submit() {
    form.post('/admin/paddle-accounts');
}
</script>

<template>
    <Head title="Add Paddle account" />

    <div class="p-6">
        <div class="mb-6">
            <Button variant="ghost" size="sm" as-child class="-ml-2">
                <Link href="/admin/paddle-accounts">
                    <ArrowLeft class="mr-1 size-4" />
                    Back to accounts
                </Link>
            </Button>
        </div>

        <Card>
            <CardHeader>
                <CardTitle>Add Paddle account</CardTitle>
                <CardDescription>
                    Enter the API key, client side token and product id for this
                    Paddle account. The key is stored encrypted and never
                    displayed again after saving.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form
                    id="create-account-form"
                    class="space-y-4"
                    @submit.prevent="submit"
                >
                    <div class="grid gap-2">
                        <Label for="account_name">Account name</Label>
                        <Input
                            id="account_name"
                            v-model="form.account_name"
                            type="text"
                            placeholder="e.g. Acme Corp Sandbox"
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
                            placeholder="e.g. SPPD"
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
                            SPPD-001254).
                        </p>
                        <InputError :message="form.errors.prefix" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="environment">Environment</Label>
                        <select
                            id="environment"
                            v-model="form.environment"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm shadow-xs"
                        >
                            <option value="sandbox">Sandbox</option>
                            <option value="live">Live</option>
                        </select>
                        <InputError :message="form.errors.environment" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="api_key">API key</Label>
                        <Input
                            id="api_key"
                            v-model="form.api_key"
                            type="password"
                            placeholder="pdl_sdbx_apikey_..."
                            autocomplete="new-password"
                            required
                        />
                        <p class="text-xs text-muted-foreground">
                            Needs permission to read products and write
                            transactions. Stored encrypted. Never displayed
                            after saving.
                        </p>
                        <InputError :message="form.errors.api_key" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="client_token">Client side token</Label>
                        <Input
                            id="client_token"
                            v-model="form.client_token"
                            type="text"
                            placeholder="test_... or live_..."
                            autocomplete="off"
                            required
                        />
                        <p class="text-xs text-muted-foreground">
                            From Paddle, Developer tools, Authentication. It
                            starts with test_ for sandbox and live_ for live.
                            It is public, so it is safe to show on the pay page.
                        </p>
                        <InputError :message="form.errors.client_token" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="product_id">Product id</Label>
                        <Input
                            id="product_id"
                            v-model="form.product_id"
                            type="text"
                            placeholder="pro_..."
                            autocomplete="off"
                            required
                        />
                        <p class="text-xs text-muted-foreground">
                            One active Paddle product. Every payment on this
                            account is sold under it, in USD or GBP.
                        </p>
                        <InputError :message="form.errors.product_id" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="webhook_secret"
                            >Webhook secret key
                            <span class="text-muted-foreground"
                                >(optional)</span
                            ></Label
                        >
                        <Input
                            id="webhook_secret"
                            v-model="form.webhook_secret"
                            type="password"
                            placeholder="pdl_ntfset_..."
                            autocomplete="new-password"
                        />
                        <p class="text-xs text-muted-foreground">
                            Optional now. After saving, add the webhook URL shown
                            on the edit page as a notification destination in
                            Paddle, then paste its secret key here.
                        </p>
                        <InputError :message="form.errors.webhook_secret" />
                    </div>

                    <div class="grid gap-2">
                        <Label>Default payment link</Label>
                        <div
                            class="rounded-lg border border-border bg-muted/40 px-4 py-3 font-mono text-sm select-all"
                        >
                            {{ defaultPaymentLink }}
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Paddle needs this as the default payment link in
                            Checkout settings, or it refuses to create
                            transactions. On a live account Paddle must approve
                            the domain first.
                        </p>
                    </div>

                    <div
                        v-if="testStatus !== 'idle'"
                        class="flex items-center gap-2 rounded-md px-3 py-2 text-sm"
                        :class="
                            testStatus === 'ok'
                                ? 'bg-green-50 text-green-700 dark:bg-green-950 dark:text-green-400'
                                : testStatus === 'fail'
                                  ? 'bg-destructive/10 text-destructive'
                                  : 'text-muted-foreground'
                        "
                    >
                        <Loader2
                            v-if="testStatus === 'testing'"
                            class="size-4 animate-spin"
                        />
                        <CheckCircle2
                            v-else-if="testStatus === 'ok'"
                            class="size-4"
                        />
                        <XCircle
                            v-else-if="testStatus === 'fail'"
                            class="size-4"
                        />
                        {{
                            testStatus === 'testing'
                                ? 'Testing connection…'
                                : testMessage
                        }}
                    </div>
                </form>
            </CardContent>
            <CardFooter class="flex justify-between">
                <Button
                    type="button"
                    variant="outline"
                    :disabled="
                        !form.api_key ||
                        !form.product_id ||
                        testStatus === 'testing'
                    "
                    @click="testConnection"
                >
                    <Loader2
                        v-if="testStatus === 'testing'"
                        class="mr-1 size-4 animate-spin"
                    />
                    <Zap v-else class="mr-1 size-4" />
                    Test connection
                </Button>
                <Button
                    type="submit"
                    form="create-account-form"
                    :disabled="form.processing"
                >
                    <Plus class="mr-1 size-4" />
                    Save account
                </Button>
            </CardFooter>
        </Card>
    </div>
</template>
