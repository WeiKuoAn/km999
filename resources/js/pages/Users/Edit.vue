<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const props = defineProps<{
    user: {
        id: number;
        name: string;
        email: string;
        role: 'super_admin' | 'admin' | 'teacher';
        is_active: boolean;
    };
    roleOptions: Array<{ value: string; label: string }>;
    canEditRole: boolean;
}>();

const form = useForm({
    name: props.user.name,
    email: props.user.email,
    password: '',
    role: props.user.role,
    is_active: props.user.is_active,
});

defineOptions({
    layout: {
        breadcrumbs: [
            { title: '用戶管理', href: '/users' },
            { title: '編輯', href: '#' },
        ],
    },
});
</script>

<template>
    <Head title="編輯用戶" />
    <div class="page-shell mx-auto w-full max-w-3xl">
        <h1 class="text-xl font-semibold">編輯用戶</h1>
        <p
            v-if="!canEditRole"
            class="mt-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900"
        >
            此為超級管理員帳號，僅超級管理員可修改。
        </p>
        <form
            class="mt-3 space-y-4 rounded-xl border p-4"
            @submit.prevent="form.put(`/users/${props.user.id}`)"
        >
            <fieldset :disabled="!canEditRole" class="space-y-4 disabled:opacity-70">
                <div class="grid gap-2">
                    <Label for="name">姓名</Label>
                    <Input id="name" v-model="form.name" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="email">電子郵件</Label>
                    <Input id="email" v-model="form.email" type="email" />
                    <InputError :message="form.errors.email" />
                </div>
                <div class="grid gap-2">
                    <Label for="password">新密碼（可留空）</Label>
                    <Input
                        id="password"
                        v-model="form.password"
                        type="password"
                    />
                    <InputError :message="form.errors.password" />
                </div>
                <div class="grid gap-2 md:grid-cols-2 md:gap-4">
                    <div class="grid gap-2">
                        <Label for="role">角色</Label>
                        <select
                            id="role"
                            v-model="form.role"
                            class="h-9 rounded-md border px-3"
                        >
                            <option
                                v-if="
                                    !roleOptions.some(
                                        (o) => o.value === form.role,
                                    )
                                "
                                :value="form.role"
                            >
                                超級管理員
                            </option>
                            <option
                                v-for="opt in roleOptions"
                                :key="opt.value"
                                :value="opt.value"
                            >
                                {{ opt.label }}
                            </option>
                        </select>
                        <InputError :message="form.errors.role" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="is_active">狀態</Label>
                        <select
                            id="is_active"
                            v-model="form.is_active"
                            class="h-9 rounded-md border px-3"
                        >
                            <option :value="true">啟用</option>
                            <option :value="false">停用</option>
                        </select>
                        <InputError :message="form.errors.is_active" />
                    </div>
                </div>
            </fieldset>
            <div class="flex gap-2">
                <Button
                    type="submit"
                    :disabled="form.processing || !canEditRole"
                    >更新</Button
                >
                <Button variant="outline" as-child
                    ><Link href="/users">返回</Link></Button
                >
            </div>
        </form>
    </div>
</template>
