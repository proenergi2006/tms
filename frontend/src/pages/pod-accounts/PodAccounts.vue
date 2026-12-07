<script setup>
  import { computed, onMounted, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { driversApi } from '@/api/masterData'
  import { podAccountApi } from '@/api/podAccount'
  import ConfirmDialog from '@/components/ConfirmDialog.vue'
  import { useAuthStore } from '@/stores/auth'
  import { formatDateTime, formatDuration } from '@/utils/format'

  // Akun login OSPOD (pod_drivers) — proxy OSPOD (repo terpisah, lihat
  // App\Modules\PodAccount di backend TMS). Menutup gap yang sebelumnya cuma
  // bisa ditutup admin lewat `php artisan pod:provision-driver` manual di
  // server OSPOD (lihat catatan di OSPOD mobile/login_screen.dart).
  //
  // Satu baris per driver LOKAL TMS yang sudah tersinkron dari SYOP
  // (syop_driver_id terisi) — digabung dengan akun OSPOD-nya kalau sudah
  // pernah diprovisioning (cross-reference syop_driver_id, dilakukan di
  // frontend supaya tidak perlu endpoint gabungan baru di backend).
  const { t } = useI18n()
  const auth = useAuthStore()
  const canManage = computed(() => auth.hasPermission('pod-account.manage'))

  const loading = ref(false)
  const loadError = ref(false)
  const drivers = ref([])
  const accounts = ref([])
  const search = ref('')

  const rows = computed(() => {
    const accountsBySyopId = new Map(accounts.value.map(a => [a.syop_driver_id, a]))

    return drivers.value
      .filter(d => d.syop_driver_id !== null && d.syop_driver_id !== undefined)
      .map(d => ({ driver: d, account: accountsBySyopId.get(d.syop_driver_id) ?? null }))
  })

  const filteredRows = computed(() => {
    if (!search.value) return rows.value
    const needle = search.value.toLowerCase()

    return rows.value.filter(r =>
      r.driver.name?.toLowerCase().includes(needle)
      || r.account?.no_telepon?.includes(needle)
      || r.driver.phone?.includes(needle),
    )
  })

  function accountStatus (row) {
    if (!row.account) return 'no_account'
    if (!row.account.is_active) return 'inactive'
    if (row.account.is_locked) return 'locked'
    return 'active'
  }

  const statusColor = { no_account: 'default', inactive: 'default', locked: 'error', active: 'success' }

  async function load () {
    loading.value = true
    loadError.value = false
    try {
      const [driversRes, accountsRes] = await Promise.all([
        driversApi.list({ per_page: 200 }),
        podAccountApi.list(),
      ])
      drivers.value = driversRes.data.data
      accounts.value = accountsRes.data.data
    } catch {
      loadError.value = true
    } finally {
      loading.value = false
    }
  }

  onMounted(load)

  // -- Dialog Buat Akun / Reset PIN (satu dialog, beda mode) --
  const pinDialog = ref(false)
  const pinDialogMode = ref('provision') // 'provision' | 'reset'
  const pinSaving = ref(false)
  const pinErrorMessage = ref(null)
  const pinForm = ref({ driverName: '', driverId: null, accountId: null, no_telepon: '', pin: '', pinConfirm: '' })

  const pinMismatch = computed(() =>
    pinForm.value.pin && pinForm.value.pinConfirm && pinForm.value.pin !== pinForm.value.pinConfirm,
  )
  const pinTooShort = computed(() => pinForm.value.pin.length > 0 && pinForm.value.pin.length < 6)

  function openProvision (row) {
    pinDialogMode.value = 'provision'
    pinForm.value = {
      driverName: row.driver.name,
      driverId: row.driver.id,
      accountId: null,
      no_telepon: row.driver.phone ?? '',
      pin: '',
      pinConfirm: '',
    }
    pinErrorMessage.value = null
    pinDialog.value = true
  }

  function openResetPin (row) {
    pinDialogMode.value = 'reset'
    pinForm.value = {
      driverName: row.driver.name,
      driverId: null,
      accountId: row.account.id,
      no_telepon: row.account.no_telepon,
      pin: '',
      pinConfirm: '',
    }
    pinErrorMessage.value = null
    pinDialog.value = true
  }

  // Dialog "PIN berhasil disimpan" — muncul SETELAH provisioning/reset PIN
  // sukses, supaya admin bisa menyalin PIN untuk disampaikan ke driver
  // (form PIN sendiri sudah tertutup saat ini, mengetik ulang dari ingatan
  // berisiko salah kirim ke driver).
  const successDialog = ref(false)
  const successDriverName = ref('')
  const successPin = ref('')
  const copyLabel = ref(null)

  async function copyPin () {
    try {
      await navigator.clipboard.writeText(successPin.value)
      copyLabel.value = t('podAccounts.copied')
    } catch {
      copyLabel.value = null
    }
  }

  async function submitPinDialog () {
    if (pinMismatch.value || pinTooShort.value) return
    pinSaving.value = true
    pinErrorMessage.value = null
    try {
      await (pinDialogMode.value === 'provision'
        ? podAccountApi.provision({
          driver_id: pinForm.value.driverId,
          no_telepon: pinForm.value.no_telepon,
          pin: pinForm.value.pin,
        })
        : podAccountApi.resetPin(pinForm.value.accountId, pinForm.value.pin))
      pinDialog.value = false
      successDriverName.value = pinForm.value.driverName
      successPin.value = pinForm.value.pin
      copyLabel.value = null
      successDialog.value = true
      await load()
    } catch (error) {
      pinErrorMessage.value = error.response?.data?.message ?? t('podAccounts.saveFailed')
    } finally {
      pinSaving.value = false
    }
  }

  // -- Aktifkan/nonaktifkan --
  // Nonaktifkan LANGSUNG memutus akses login driver — beda dari aktifkan
  // (tidak destruktif), jadi cuma nonaktifkan yang digerbang ConfirmDialog
  // supaya klik tidak sengaja tidak langsung mengunci driver dari app-nya.
  const toggling = ref(null)
  const deactivateDialog = ref(false)
  const rowToDeactivate = ref(null)

  function toggleActive (row) {
    if (row.account.is_active) {
      rowToDeactivate.value = row
      deactivateDialog.value = true
      return
    }
    doToggleActive(row)
  }

  async function doToggleActive (row) {
    toggling.value = row.account.id
    try {
      await podAccountApi.update(row.account.id, { is_active: !row.account.is_active })
      deactivateDialog.value = false
      await load()
    } finally {
      toggling.value = null
    }
  }

  // -- Buka kunci --
  const unlockDialog = ref(false)
  const unlocking = ref(false)
  const rowToUnlock = ref(null)

  function confirmUnlock (row) {
    rowToUnlock.value = row
    unlockDialog.value = true
  }

  async function doUnlock () {
    unlocking.value = true
    try {
      await podAccountApi.unlock(rowToUnlock.value.account.id)
      unlockDialog.value = false
      await load()
    } finally {
      unlocking.value = false
    }
  }

  // -- Rekap Perilaku (behavior-summary) --
  const behaviorDialog = ref(false)
  const behaviorLoading = ref(false)
  const behaviorError = ref(false)
  const behaviorDriverName = ref('')
  const behaviorAccountId = ref(null)
  const behaviorSummary = ref(null)

  function defaultMonthRange () {
    const now = new Date()
    const from = new Date(now.getFullYear(), now.getMonth(), 1)

    return { from: from.toISOString().slice(0, 10), to: now.toISOString().slice(0, 10) }
  }

  const behaviorRange = ref(defaultMonthRange())

  async function loadBehaviorSummary () {
    behaviorLoading.value = true
    behaviorError.value = false
    try {
      const { data } = await podAccountApi.behaviorSummary(behaviorAccountId.value, {
        date_from: behaviorRange.value.from,
        date_to: behaviorRange.value.to,
      })
      behaviorSummary.value = data
    } catch {
      behaviorError.value = true
    } finally {
      behaviorLoading.value = false
    }
  }

  function openBehaviorSummary (row) {
    behaviorDriverName.value = row.driver.name
    behaviorAccountId.value = row.account.id
    behaviorRange.value = defaultMonthRange()
    behaviorSummary.value = null
    behaviorDialog.value = true
    loadBehaviorSummary()
  }

  // Naik = memburuk (merah), turun = membaik (hijau) — SEMUA field di sini
  // adalah hitungan insiden, bukan volume kerja (total_shipments/
  // total_driving_minutes sengaja tidak dibandingkan, "lebih banyak
  // pengiriman" bukan hal buruk).
  function trendInfo (field) {
    const prevPeriod = behaviorSummary.value?.previous_period
    if (!prevPeriod) return null
    const delta = (behaviorSummary.value[field] ?? 0) - (prevPeriod[field] ?? 0)
    if (delta === 0) return { text: t('podAccounts.trendSame'), color: 'text-medium-emphasis' }

    const arrow = delta > 0 ? '▲' : '▼'

    return { text: `${arrow} ${Math.abs(delta)} ${t('podAccounts.vsPreviousPeriod')}`, color: delta > 0 ? 'text-error' : 'text-success' }
  }

  const headers = computed(() => [
    { title: t('podAccounts.name'), key: 'name' },
    { title: t('podAccounts.phone'), key: 'phone' },
    { title: t('common.branch'), key: 'branch' },
    { title: t('common.status'), key: 'status' },
    { title: t('podAccounts.lastLogin'), key: 'lastLogin' },
    { title: t('common.actions'), key: 'actions', sortable: false, align: 'end' },
  ])

  // -- Peringkat Perilaku (lintas driver) --
  const rankingDialog = ref(false)
  const rankingLoading = ref(false)
  const rankingError = ref(false)
  const rankingRange = ref(defaultMonthRange())
  const rankingData = ref([])

  const rankingHeaders = computed(() => [
    { title: t('podAccounts.name'), key: 'nama' },
    { title: t('podAccounts.incidentCount'), key: 'incident_count' },
    { title: t('podAccounts.totalShipments'), key: 'total_shipments' },
    { title: t('podAccounts.excessiveStopCount'), key: 'excessive_stop_count' },
    { title: t('podAccounts.harshDrivingEventCount'), key: 'harsh_driving_event_count' },
    { title: t('podAccounts.speedingEpisodeCount'), key: 'speeding_episode_count' },
    { title: t('podAccounts.insufficientRestShiftCount'), key: 'insufficient_rest_shift_count' },
    { title: t('podAccounts.nightDrivingShipmentCount'), key: 'night_driving_shipment_count' },
  ])

  async function loadRanking () {
    rankingLoading.value = true
    rankingError.value = false
    try {
      const { data } = await podAccountApi.fleetBehaviorSummary({
        date_from: rankingRange.value.from,
        date_to: rankingRange.value.to,
      })
      rankingData.value = data.data
    } catch {
      rankingError.value = true
    } finally {
      rankingLoading.value = false
    }
  }

  function openRanking () {
    rankingRange.value = defaultMonthRange()
    rankingData.value = []
    rankingDialog.value = true
    loadRanking()
  }
</script>

<template>
  <div>
    <div class="d-flex align-center mb-1 flex-wrap ga-2">
      <h1 class="text-h5">{{ t('podAccounts.title') }}</h1>
      <v-spacer />
      <v-btn prepend-icon="mdi-podium" variant="tonal" @click="openRanking">{{ t('podAccounts.ranking') }}</v-btn>
    </div>

    <p class="text-body-2 text-medium-emphasis mb-4">{{ t('podAccounts.subtitle') }}</p>

    <v-alert v-if="loadError" class="mb-4" type="warning" variant="tonal">{{ t('podAccounts.unreachable') }}</v-alert>

    <v-card class="mb-4">
      <v-card-text>
        <v-text-field
          v-model="search"
          clearable
          density="compact"
          :label="t('podAccounts.searchPlaceholder')"
          prepend-inner-icon="mdi-magnify"
        />
      </v-card-text>
    </v-card>

    <v-card :loading="loading">
      <v-data-table :headers="headers" :items="filteredRows" :no-data-text="t('podAccounts.noDrivers')">
        <template #item.name="{ item }">{{ item.driver.name }}</template>

        <template #item.phone="{ item }">{{ item.account?.no_telepon ?? item.driver.phone ?? '-' }}</template>

        <template #item.branch="{ item }">{{ item.driver.branch?.name ?? '-' }}</template>

        <template #item.status="{ item }">
          <v-chip :color="statusColor[accountStatus(item)]" size="small" variant="tonal">
            {{ t(`podAccounts.status.${accountStatus(item)}`) }}
          </v-chip>
        </template>

        <template #item.lastLogin="{ item }">
          {{ item.account?.last_login_at ? formatDateTime(item.account.last_login_at) : t('podAccounts.neverLoggedIn') }}
        </template>

        <template #item.actions="{ item }">
          <template v-if="!item.account">
            <v-btn
              v-if="canManage"
              color="primary"
              size="small"
              variant="text"
              @click="openProvision(item)"
            >{{ t('podAccounts.createAccount') }}</v-btn>

            <span v-else class="text-caption text-medium-emphasis">-</span>
          </template>

          <template v-else>
            <v-btn
              icon="mdi-chart-box-outline"
              size="small"
              :title="t('podAccounts.behaviorSummary')"
              variant="text"
              @click="openBehaviorSummary(item)"
            />

            <template v-if="canManage">
              <v-btn
                icon="mdi-lock-reset"
                size="small"
                :title="t('podAccounts.resetPin')"
                variant="text"
                @click="openResetPin(item)"
              />

              <v-btn
                v-if="item.account.is_locked"
                icon="mdi-lock-open-variant-outline"
                :loading="unlocking && rowToUnlock === item"
                size="small"
                :title="t('podAccounts.unlock')"
                variant="text"
                @click="confirmUnlock(item)"
              />

              <v-btn
                :icon="item.account.is_active ? 'mdi-account-off-outline' : 'mdi-account-check-outline'"
                :loading="toggling === item.account.id"
                size="small"
                :title="item.account.is_active ? t('podAccounts.deactivate') : t('podAccounts.activate')"
                variant="text"
                @click="toggleActive(item)"
              />
            </template>
          </template>
        </template>
      </v-data-table>
    </v-card>

    <!-- Dialog Buat Akun / Reset PIN -->
    <v-dialog v-model="pinDialog" max-width="440">
      <v-card>
        <v-card-title>
          {{ pinDialogMode === 'provision' ? t('podAccounts.provisionTitle') : t('podAccounts.resetPinTitle') }}
        </v-card-title>

        <v-card-text>
          <v-alert v-if="pinErrorMessage" class="mb-4" type="error" variant="tonal">{{ pinErrorMessage }}</v-alert>

          <div class="text-body-2 text-medium-emphasis mb-3">{{ pinForm.driverName }}</div>

          <v-text-field
            v-if="pinDialogMode === 'provision'"
            v-model="pinForm.no_telepon"
            :label="t('podAccounts.phone')"
          />

          <v-text-field
            v-model="pinForm.pin"
            :error-messages="pinTooShort ? [t('podAccounts.pinHint')] : []"
            :hint="t('podAccounts.pinHint')"
            :label="t('podAccounts.pinLabel')"
            maxlength="20"
            persistent-hint
            type="password"
          />

          <v-text-field
            v-model="pinForm.pinConfirm"
            class="mt-2"
            :error-messages="pinMismatch ? [t('podAccounts.pinMismatch')] : []"
            :label="t('podAccounts.pinConfirmLabel')"
            maxlength="20"
            type="password"
          />
        </v-card-text>

        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="pinDialog = false">{{ t('common.cancel') }}</v-btn>

          <v-btn
            color="primary"
            :disabled="pinMismatch || pinTooShort || !pinForm.pin"
            :loading="pinSaving"
            variant="flat"
            @click="submitPinDialog"
          >{{ t('common.save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <ConfirmDialog
      v-model="unlockDialog"
      confirm-color="primary"
      :confirm-text="t('podAccounts.unlock')"
      :loading="unlocking"
      :message="t('podAccounts.unlockConfirmMessage', { name: rowToUnlock?.driver?.name })"
      :title="t('podAccounts.unlockTitle')"
      @confirm="doUnlock"
    />

    <ConfirmDialog
      v-model="deactivateDialog"
      confirm-color="error"
      :confirm-text="t('podAccounts.deactivate')"
      :loading="toggling === rowToDeactivate?.account?.id"
      :message="t('podAccounts.deactivateConfirmMessage', { name: rowToDeactivate?.driver?.name })"
      :title="t('podAccounts.deactivateTitle')"
      @confirm="doToggleActive(rowToDeactivate)"
    />

    <!-- Dialog sukses simpan PIN — tawarkan salin supaya tidak perlu diketik ulang dari ingatan ke driver -->
    <v-dialog v-model="successDialog" max-width="420">
      <v-card>
        <v-card-title class="d-flex align-center ga-2">
          <v-icon color="success" icon="mdi-check-circle-outline" />
          {{ t('podAccounts.pinSavedTitle') }}
        </v-card-title>

        <v-card-text>
          <p class="text-body-2 mb-3">{{ t('podAccounts.pinSavedMessage', { name: successDriverName }) }}</p>

          <v-text-field
            v-model="successPin"
            :append-inner-icon="copyLabel ? 'mdi-check' : 'mdi-content-copy'"
            :label="t('podAccounts.pinLabel')"
            readonly
            @click:append-inner="copyPin"
          />

          <div v-if="copyLabel" class="text-caption text-success">{{ copyLabel }}</div>
        </v-card-text>

        <v-card-actions>
          <v-spacer />
          <v-btn color="primary" variant="flat" @click="successDialog = false">{{ t('common.close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Rekap Perilaku — dihitung ULANG di OSPOD setiap dibuka (bukan pre-agregat), lihat TmsController::behaviorSummary. -->
    <v-dialog v-model="behaviorDialog" max-width="560">
      <v-card>
        <v-card-title>{{ t('podAccounts.behaviorSummary') }} — {{ behaviorDriverName }}</v-card-title>

        <v-card-text>
          <v-row dense>
            <v-col cols="6">
              <v-text-field v-model="behaviorRange.from" density="compact" :label="t('shipments.dateFrom')" type="date" />
            </v-col>

            <v-col cols="6">
              <v-text-field v-model="behaviorRange.to" density="compact" :label="t('shipments.dateTo')" type="date" />
            </v-col>
          </v-row>

          <v-btn
            class="mb-4"
            :loading="behaviorLoading"
            size="small"
            variant="tonal"
            @click="loadBehaviorSummary"
          >
            {{ t('podAccounts.applyRange') }}
          </v-btn>

          <v-alert v-if="behaviorError" type="warning" variant="tonal">{{ t('podAccounts.behaviorSummaryUnreachable') }}</v-alert>

          <v-row v-else-if="behaviorSummary" dense>
            <v-col cols="6" sm="4">
              <div class="text-caption text-medium-emphasis">{{ t('podAccounts.totalShipments') }}</div>
              <div class="text-h6">{{ behaviorSummary.total_shipments }}</div>
            </v-col>

            <v-col cols="6" sm="4">
              <div class="text-caption text-medium-emphasis">{{ t('podAccounts.totalDrivingHours') }}</div>
              <div class="text-h6">{{ formatDuration(behaviorSummary.total_driving_minutes) }}</div>
            </v-col>

            <v-col cols="6" sm="4">
              <div class="text-caption text-medium-emphasis">{{ t('podAccounts.excessiveStopCount') }}</div>
              <div class="text-h6" :class="behaviorSummary.excessive_stop_count > 0 ? 'text-warning' : ''">{{ behaviorSummary.excessive_stop_count }}</div>
              <div v-if="trendInfo('excessive_stop_count')" class="text-caption" :class="trendInfo('excessive_stop_count').color">{{ trendInfo('excessive_stop_count').text }}</div>
            </v-col>

            <v-col cols="6" sm="4">
              <div class="text-caption text-medium-emphasis">{{ t('podAccounts.harshDrivingEventCount') }}</div>
              <div class="text-h6" :class="behaviorSummary.harsh_driving_event_count > 0 ? 'text-error' : ''">{{ behaviorSummary.harsh_driving_event_count }}</div>
              <div v-if="trendInfo('harsh_driving_event_count')" class="text-caption" :class="trendInfo('harsh_driving_event_count').color">{{ trendInfo('harsh_driving_event_count').text }}</div>
            </v-col>

            <v-col cols="6" sm="4">
              <div class="text-caption text-medium-emphasis">{{ t('podAccounts.speedingEpisodeCount') }}</div>
              <div class="text-h6" :class="behaviorSummary.speeding_episode_count > 0 ? 'text-error' : ''">{{ behaviorSummary.speeding_episode_count }}</div>
              <div v-if="trendInfo('speeding_episode_count')" class="text-caption" :class="trendInfo('speeding_episode_count').color">{{ trendInfo('speeding_episode_count').text }}</div>
            </v-col>

            <v-col cols="6" sm="4">
              <div class="text-caption text-medium-emphasis">{{ t('podAccounts.insufficientRestShiftCount') }}</div>
              <div class="text-h6" :class="behaviorSummary.insufficient_rest_shift_count > 0 ? 'text-error' : ''">{{ behaviorSummary.insufficient_rest_shift_count }}</div>
              <div v-if="trendInfo('insufficient_rest_shift_count')" class="text-caption" :class="trendInfo('insufficient_rest_shift_count').color">{{ trendInfo('insufficient_rest_shift_count').text }}</div>
            </v-col>

            <v-col cols="6" sm="4">
              <div class="text-caption text-medium-emphasis">{{ t('podAccounts.nightDrivingShipmentCount') }}</div>
              <div class="text-h6" :class="behaviorSummary.night_driving_shipment_count > 0 ? 'text-warning' : ''">{{ behaviorSummary.night_driving_shipment_count }}</div>
              <div v-if="trendInfo('night_driving_shipment_count')" class="text-caption" :class="trendInfo('night_driving_shipment_count').color">{{ trendInfo('night_driving_shipment_count').text }}</div>
            </v-col>
          </v-row>

          <p v-if="behaviorSummary?.previous_period" class="text-caption text-medium-emphasis mt-3">
            {{ t('podAccounts.comparedTo') }}: {{ behaviorSummary.previous_period.period.from }} – {{ behaviorSummary.previous_period.period.to }}
          </p>
        </v-card-text>

        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="behaviorDialog = false">{{ t('common.close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Peringkat Perilaku — driver mana yang paling banyak insiden dalam rentang tanggal, tanpa perlu tahu namanya dulu. -->
    <v-dialog v-model="rankingDialog" max-width="900">
      <v-card>
        <v-card-title>{{ t('podAccounts.ranking') }}</v-card-title>

        <v-card-text>
          <v-row dense>
            <v-col cols="6">
              <v-text-field v-model="rankingRange.from" density="compact" :label="t('shipments.dateFrom')" type="date" />
            </v-col>

            <v-col cols="6">
              <v-text-field v-model="rankingRange.to" density="compact" :label="t('shipments.dateTo')" type="date" />
            </v-col>
          </v-row>

          <v-btn
            class="mb-4"
            :loading="rankingLoading"
            size="small"
            variant="tonal"
            @click="loadRanking"
          >
            {{ t('podAccounts.applyRange') }}
          </v-btn>

          <v-alert v-if="rankingError" type="warning" variant="tonal">{{ t('podAccounts.behaviorSummaryUnreachable') }}</v-alert>

          <v-data-table
            v-else
            density="compact"
            :headers="rankingHeaders"
            :items="rankingData"
            :items-per-page="10"
            :no-data-text="t('podAccounts.noRankingData')"
          >
            <template #item.incident_count="{ item }">
              <span class="font-weight-bold" :class="item.incident_count > 0 ? 'text-error' : ''">{{ item.incident_count }}</span>
            </template>
          </v-data-table>
        </v-card-text>

        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="rankingDialog = false">{{ t('common.close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>
