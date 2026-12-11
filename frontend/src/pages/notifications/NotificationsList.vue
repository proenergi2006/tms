<script setup>
  import { useAuthStore } from '@/stores/auth'
  import { computed, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { notificationsApi } from '@/api/assets'
  import { formatDateTime } from '@/utils/format'

  // Riwayat Notifikasi — daftar lengkap (bell di topbar hanya menampilkan
  // 20 terbaru), FR-11/FR-17.
  const { t } = useI18n()
  const items = ref([])
  const totalItems = ref(0)
  const loading = ref(false)
  const page = ref(1)
  const itemsPerPage = ref(15)
  const filter = ref('all')

  const headers = computed(() => [
    { title: t('common.rowNo'), key: 'no', sortable: false, width: 56 },
    { title: '', key: 'is_read', sortable: false, width: 40 },
    { title: t('notifications.message'), key: 'message', sortable: false },
    { title: t('notifications.type'), key: 'type', sortable: false },
    { title: t('notifications.time'), key: 'created_at', sortable: false },
    ...(auth.hasPermission('notification.resolve') ? [{ title: t('notifications.followUp'), key: 'resolve', sortable: false, width: 260 }] : []),
  ])

  const auth = useAuthStore()

  async function load () {
    loading.value = true
    try {
      const params = { page: page.value, per_page: itemsPerPage.value }
      if (filter.value === 'unread') params.is_read = false
      if (filter.value === 'read') params.is_read = true

      const { data } = await notificationsApi.list(params)
      items.value = data.data
      totalItems.value = data.meta?.total ?? data.data.length
    } finally {
      loading.value = false
    }
  }

  function applyFilter () {
    page.value = 1
    load()
  }

  async function markRead (item) {
    if (item.is_read) return
    item.is_read = true
    await notificationsApi.markRead(item.id)
  }

  const markingAll = ref(false)
  async function markAllRead () {
    markingAll.value = true
    try {
      await notificationsApi.markAllRead()
      await load()
    } finally {
      markingAll.value = false
    }
  }

  // Tindak lanjut (resolve) beda dari sekadar "dibaca" — mencatat SIAPA yang
  // menangani & catatan apa yang dilakukan, lihat NotificationController::resolve.
  const resolveDialog = ref(false)
  const resolveTarget = ref(null)
  const resolveNote = ref('')
  const resolving = ref(false)

  function openResolveDialog (item) {
    resolveTarget.value = item
    resolveNote.value = ''
    resolveDialog.value = true
  }

  async function confirmResolve () {
    resolving.value = true
    try {
      const { data } = await notificationsApi.resolve(resolveTarget.value.id, resolveNote.value || null)
      Object.assign(resolveTarget.value, data.data)
      resolveDialog.value = false
    } finally {
      resolving.value = false
    }
  }
</script>

<template>
  <div>
    <div class="d-flex align-center mb-4 flex-wrap ga-2">
      <h1 class="text-h5">{{ t('notifications.title') }}</h1>
      <v-spacer />

      <v-btn :loading="markingAll" prepend-icon="mdi-check-all" variant="tonal" @click="markAllRead">
        {{ t('notifications.markAllRead') }}
      </v-btn>
    </div>

    <v-tabs v-model="filter" class="mb-4" @update:model-value="applyFilter">
      <v-tab value="all">{{ t('notifications.all') }}</v-tab>
      <v-tab value="unread">{{ t('notifications.unread') }}</v-tab>
      <v-tab value="read">{{ t('notifications.read') }}</v-tab>
    </v-tabs>

    <v-card>
      <v-data-table-server
        v-model:items-per-page="itemsPerPage"
        v-model:page="page"
        :headers="headers"
        :items="items"
        :items-length="totalItems"
        :loading="loading"
        @update:options="load"
      >
        <template #item.no="{ index }">
          {{ (page - 1) * itemsPerPage + index + 1 }}
        </template>

        <template #item.is_read="{ item }">
          <v-icon v-if="!item.is_read" color="primary" icon="mdi-circle-small" />
        </template>

        <template #item.message="{ item }">
          <span :class="item.is_read ? '' : 'font-weight-bold'" style="cursor:pointer" @click="markRead(item)">
            {{ item.message }}
          </span>
        </template>

        <template #item.type="{ item }">
          <v-chip
            :color="item.type === 'pod_sos_alert' ? 'error' : undefined"
            :prepend-icon="item.type === 'pod_sos_alert' ? 'mdi-alert-octagon' : undefined"
            size="small"
            :variant="item.type === 'pod_sos_alert' ? 'flat' : 'tonal'"
          >
            {{ item.type }}
          </v-chip>
        </template>

        <template #item.created_at="{ item }">
          {{ formatDateTime(item.created_at) }}
        </template>

        <template #item.resolve="{ item }">
          <div v-if="item.resolved_at">
            <v-chip color="success" prepend-icon="mdi-check-circle" size="small" variant="tonal">
              {{ t('notifications.resolvedBy', { name: item.resolved_by, date: formatDateTime(item.resolved_at) }) }}
            </v-chip>

            <div v-if="item.resolution_note" class="text-caption text-medium-emphasis mt-1">
              {{ item.resolution_note }}
            </div>
          </div>

          <v-btn v-else size="small" variant="outlined" @click="openResolveDialog(item)">
            {{ t('notifications.markResolved') }}
          </v-btn>
        </template>
      </v-data-table-server>
    </v-card>

    <v-dialog v-model="resolveDialog" max-width="480">
      <v-card>
        <v-card-title>{{ t('notifications.markResolved') }}</v-card-title>

        <v-card-text>
          <p class="text-body-2 mb-3">{{ resolveTarget?.message }}</p>

          <v-textarea
            v-model="resolveNote"
            auto-grow
            :label="t('notifications.resolutionNote')"
            rows="2"
          />
        </v-card-text>

        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="resolveDialog = false">{{ t('common.cancel') }}</v-btn>

          <v-btn color="primary" :loading="resolving" variant="flat" @click="confirmResolve">
            {{ t('common.save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>
