<script setup>
import { ref, computed, onMounted } from 'vue';
import api from './api';

const token = ref(localStorage.getItem('taskflow_token') || '');
const user = ref(JSON.parse(localStorage.getItem('taskflow_user') || 'null'));
const view = ref('login'); // login | register | board

const authForm = ref({ name: '', email: '', password: '' });
const authError = ref('');
const authLoading = ref(false);

const isLoggedIn = computed(() => !!token.value);

const openTasks = ref([]);
const myTasks = ref([]);
const allTasks = ref([]);
const newTask = ref({ title: '', description: '', depends_on_task_id: '' });
const actionMessage = ref('');
const actionError = ref('');

function persistAuth(payload) {
    token.value = payload.token;
    user.value = payload.user;
    localStorage.setItem('taskflow_token', payload.token);
    localStorage.setItem('taskflow_user', JSON.stringify(payload.user));
}

function clearAuth() {
    token.value = '';
    user.value = null;
    localStorage.removeItem('taskflow_token');
    localStorage.removeItem('taskflow_user');
    view.value = 'login';
}

async function submitRegister() {
    authError.value = '';
    authLoading.value = true;
    try {
        const { data } = await api.post('/register', authForm.value);
        persistAuth(data);
        await loadTasks();
        view.value = 'board';
    } catch (e) {
        authError.value = e.response?.data?.message || 'Registration failed.';
    } finally {
        authLoading.value = false;
    }
}

async function submitLogin() {
    authError.value = '';
    authLoading.value = true;
    try {
        const { data } = await api.post('/login', {
            email: authForm.value.email,
            password: authForm.value.password,
        });
        persistAuth(data);
        await loadTasks();
        view.value = 'board';
    } catch (e) {
        authError.value = e.response?.data?.message || 'Login failed.';
    } finally {
        authLoading.value = false;
    }
}

async function logout() {
    try {
        await api.post('/logout');
    } catch (e) {
        // ignore — we clear local state regardless
    }
    clearAuth();
}

async function loadTasks() {
    const [openRes, mineRes, allRes] = await Promise.all([
        api.get('/tasks', { params: { status: 'open' } }),
        api.get('/tasks', { params: { mine: 1 } }),
        api.get('/tasks'),
    ]);
    openTasks.value = openRes.data;
    myTasks.value = mineRes.data;
    allTasks.value = allRes.data;
}

async function createTask() {
    actionError.value = '';
    actionMessage.value = '';
    try {
        await api.post('/tasks', {
            title: newTask.value.title,
            description: newTask.value.description || null,
            depends_on_task_id: newTask.value.depends_on_task_id || null,
        });
        newTask.value = { title: '', description: '', depends_on_task_id: '' };
        actionMessage.value = 'Task created.';
        await loadTasks();
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not create task.';
    }
}

async function claim(task) {
    actionError.value = '';
    actionMessage.value = '';
    try {
        await api.post(`/tasks/${task.id}/claim`);
        actionMessage.value = `Claimed "${task.title}".`;
        await loadTasks();
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not claim task (already taken).';
        await loadTasks();
    }
}

async function markDone(task) {
    actionError.value = '';
    actionMessage.value = '';
    try {
        await api.post(`/tasks/${task.id}/done`);
        actionMessage.value = `Marked "${task.title}" done.`;
        await loadTasks();
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not mark task done (dependency not finished?).';
    }
}

onMounted(async () => {
    if (isLoggedIn.value) {
        view.value = 'board';
        try {
            await loadTasks();
        } catch (e) {
            clearAuth();
        }
    }
});

</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-900">
        <header class="bg-slate-900 text-white px-6 py-4 flex items-center justify-between">
            <h1 class="text-xl font-semibold">TaskFlow</h1>
            <div v-if="isLoggedIn" class="flex items-center gap-4 text-sm">
                <span>{{ user?.name }}</span>
                <button @click="logout" class="bg-slate-700 hover:bg-slate-600 px-3 py-1 rounded">Log out</button>
            </div>
        </header>

        <main class="max-w-4xl mx-auto p-6">
            <template v-if="!isLoggedIn">
                <div class="max-w-sm mx-auto bg-white rounded-lg shadow p-6">
                    <div class="flex gap-4 mb-4 text-sm font-medium">
                        <button
                            :class="view === 'login' ? 'text-slate-900 border-b-2 border-slate-900' : 'text-slate-400'"
                            @click="view = 'login'; authError = ''"
                        >Log in</button>
                        <button
                            :class="view === 'register' ? 'text-slate-900 border-b-2 border-slate-900' : 'text-slate-400'"
                            @click="view = 'register'; authError = ''"
                        >Register</button>
                    </div>

                    <form v-if="view === 'login'" @submit.prevent="submitLogin" class="space-y-3">
                        <input v-model="authForm.email" type="email" placeholder="Email" required
                               class="w-full border rounded px-3 py-2" />
                        <input v-model="authForm.password" type="password" placeholder="Password" required
                               class="w-full border rounded px-3 py-2" />
                        <button type="submit" :disabled="authLoading"
                                class="w-full bg-slate-900 text-white rounded px-3 py-2 disabled:opacity-50">
                            {{ authLoading ? 'Logging in...' : 'Log in' }}
                        </button>
                    </form>

                    <form v-else @submit.prevent="submitRegister" class="space-y-3">
                        <input v-model="authForm.name" type="text" placeholder="Name" required
                               class="w-full border rounded px-3 py-2" />
                        <input v-model="authForm.email" type="email" placeholder="Email" required
                               class="w-full border rounded px-3 py-2" />
                        <input v-model="authForm.password" type="password" placeholder="Password (min 6 chars)" required minlength="6"
                               class="w-full border rounded px-3 py-2" />
                        <button type="submit" :disabled="authLoading"
                                class="w-full bg-slate-900 text-white rounded px-3 py-2 disabled:opacity-50">
                            {{ authLoading ? 'Creating account...' : 'Create account' }}
                        </button>
                    </form>

                    <p v-if="authError" class="text-red-600 text-sm mt-3">{{ authError }}</p>
                </div>
            </template>

            <template v-else>
                <div v-if="actionMessage" class="bg-green-100 text-green-800 rounded px-4 py-2 mb-4 text-sm">{{ actionMessage }}</div>
                <div v-if="actionError" class="bg-red-100 text-red-800 rounded px-4 py-2 mb-4 text-sm">{{ actionError }}</div>

                <section class="bg-white rounded-lg shadow p-6 mb-6">
                    <h2 class="font-semibold mb-3">Create a task</h2>
                    <form @submit.prevent="createTask" class="grid gap-3 sm:grid-cols-2">
                        <input v-model="newTask.title" type="text" placeholder="Title" required
                               class="border rounded px-3 py-2 sm:col-span-2" />
                        <textarea v-model="newTask.description" placeholder="Description (optional)"
                                  class="border rounded px-3 py-2 sm:col-span-2"></textarea>
                        <select v-model="newTask.depends_on_task_id" class="border rounded px-3 py-2 sm:col-span-2">
                            <option value="">No dependency</option>
                            <option v-for="t in allTasks" :key="t.id" :value="t.id">
                                Depends on #{{ t.id }} — {{ t.title }} ({{ t.status }})
                            </option>
                        </select>
                        <button type="submit" class="bg-slate-900 text-white rounded px-3 py-2 sm:col-span-2">Create</button>
                    </form>
                </section>

                <section class="bg-white rounded-lg shadow p-6 mb-6">
                    <h2 class="font-semibold mb-3">Open tasks</h2>
                    <p v-if="openTasks.length === 0" class="text-slate-500 text-sm">No open tasks.</p>
                    <ul class="space-y-2">
                        <li v-for="t in openTasks" :key="t.id" class="flex items-center justify-between border rounded px-3 py-2">
                            <div>
                                <p class="font-medium">{{ t.title }}</p>
                                <p class="text-xs text-slate-500" v-if="t.depends_on_task_id">depends on #{{ t.depends_on_task_id }}</p>
                            </div>
                            <button @click="claim(t)" class="bg-emerald-600 hover:bg-emerald-500 text-white text-sm rounded px-3 py-1">Claim</button>
                        </li>
                    </ul>
                </section>

                <section class="bg-white rounded-lg shadow p-6">
                    <h2 class="font-semibold mb-3">My tasks</h2>
                    <p v-if="myTasks.length === 0" class="text-slate-500 text-sm">You have no assigned tasks.</p>
                    <ul class="space-y-2">
                        <li v-for="t in myTasks" :key="t.id" class="flex items-center justify-between border rounded px-3 py-2">
                            <div>
                                <p class="font-medium">{{ t.title }} <span class="text-xs text-slate-400">({{ t.status }})</span></p>
                                <p class="text-xs text-slate-500" v-if="t.depends_on_task_id">depends on #{{ t.depends_on_task_id }}</p>
                            </div>
                            <button v-if="t.status !== 'done'" @click="markDone(t)"
                                    class="bg-slate-900 hover:bg-slate-700 text-white text-sm rounded px-3 py-1">Mark done</button>
                            <span v-else class="text-emerald-600 text-sm font-medium">Done</span>
                        </li>
                    </ul>
                </section>
            </template>
        </main>
    </div>
</template>
