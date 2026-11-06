<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api/client'
import { messageFor } from '../api/errors'
import AuthLayout from '../components/AuthLayout.vue'

const route = useRoute()
const token = typeof route.query.token === 'string' ? route.query.token : ''
const state = ref<'checking' | 'done' | 'failed'>('checking')
const error = ref<string | null>(null)

onMounted(async () => {
  if (token === '') {
    error.value = 'Ce lien de confirmation est incomplet.'
    state.value = 'failed'

    return
  }
  try {
    await api('POST', '/web/verify-email', { token })
    state.value = 'done'
  } catch (failure) {
    error.value = messageFor(failure)
    state.value = 'failed'
  }
})
</script>

<template>
  <AuthLayout headline="Confirmation de l’adresse e-mail" text="Un lien à usage unique prouve que l’adresse saisie est bien la vôtre." facts="Un administrateur étudie ensuite votre demande.">
    <div class="box">
      <h1>Adresse e-mail</h1>
      <p v-if="state === 'checking'" class="info">Vérification du lien…</p>
      <template v-else-if="state === 'done'">
        <p class="ok" role="status">Adresse confirmée.</p>
        <p class="info">Votre demande de compte est maintenant visible des administrateurs. Vous pourrez vous connecter dès qu’un administrateur l’aura acceptée.</p>
      </template>
      <p v-else class="error" role="alert">{{ error }}</p>
      <p class="alt"><RouterLink :to="{ name: 'login' }">Retour à la connexion</RouterLink></p>
    </div>
  </AuthLayout>
</template>

<style scoped>
.box { display: flex; flex-direction: column; gap: 16px; }
h1 { font-size: 28px; font-weight: 700; letter-spacing: -0.01em; }
.info { color: var(--mut); }
.ok { color: var(--acc); font-weight: 500; }
.error { padding: 10px 12px; border-radius: var(--radius); background: var(--bad-bg); border: 1px solid var(--bad-line); color: var(--bad); font-size: 13px; }
.alt { color: var(--mut); }
</style>
