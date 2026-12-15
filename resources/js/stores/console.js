import { defineStore } from 'pinia'
import http from '../lib/http'

// Session de la console (admin.jibiat-marchand.com)
export const useConsoleStore = defineStore('console', {
  state: () => ({ admin: null, loaded: false, pendingPayments: 0, unreadMessages: 0, todo: 0 }),
  actions: {
    async fetch() {
      try {
        this.admin = (await http.get('/console/auth/me')).data.data
      } catch (error) {
        if (![401, 403].includes(error.response?.status)) throw error
        this.admin = null
      } finally {
        this.loaded = true
      }
    },
    // Pastilles du menu : actions en attente (« À traiter »), paiements Wave à valider, conversations non lues
    async refreshPending() {
      try {
        const { meta } = (await http.get('/console/todo')).data
        this.todo = meta.badge
        this.pendingPayments = meta.pending_payments
        this.unreadMessages = meta.unread_messages
      } catch {
        // Pastille seulement : une erreur passagère ne bloque rien
      }
    },
    async logout() {
      try {
        await http.post('/console/auth/logout')
      } finally {
        this.admin = null
      }
    },
  },
})
