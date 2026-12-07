<script setup>
  import { computed, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { driverScoringApi } from '@/api/driverScoring'
  import ConfirmDialog from '@/components/ConfirmDialog.vue'
  import { useAuthStore } from '@/stores/auth'
  import { periodOptions } from '@/utils/driverScoring'
  import AppealsTab from './AppealsTab.vue'
  import ConfigTab from './ConfigTab.vue'
  import EventsTab from './EventsTab.vue'
  import RankingTab from './RankingTab.vue'

  // Penilaian Driver (BRD Penilaian Driver). Periode dipakai bersama semua tab;
  // `refreshKey` memaksa tab memuat ulang setelah tarik data / finalisasi.
  const { t, locale } = useI18n()
  const auth = useAuthStore()

  const canConfigure = computed(() => auth.hasPermission('driver-score.configure'))
  const periods = computed(() => periodOptions(locale.value))
  const period = ref(periods.value[0].value)
  const tab = ref('ranking')
  const refreshKey = ref(0)

  const syncing = ref(false)
  const finalizeOpen = ref(false)
  const snack = ref({ show: false, text: '', color: 'success' })

  function notify (text, color = 'success') {
    snack.value = { show: true, text, color }
  }

  async function sync () {
    syncing.value = true
    try {
      const { data } = await driverScoringApi.sync()
      notify(t('driverScoring.syncDone', { trips: data.trips, events: data.events }))
      refreshKey.value++
    } catch {
      notify(t('driverScoring.syncFail'), 'error')
    } finally {
      syncing.value = false
    }
  }

  function confirmFinalize () {
    finalizeOpen.value = false
    finalize(false)
  }

  async function finalize (force = false) {
    try {
      await driverScoringApi.finalize(period.value, force)
      notify(t('driverScoring.finalizedOk'))
      refreshKey.value++
    } catch (error) {
      const message = error.response?.data?.message
      if (error.response?.status === 422 && !force && globalThis.confirm(`${message}\n\n${t('driverScoring.finalizeForce')}`)) {
        await finalize(true)

        return
      }
      notify(message ?? t('driverScoring.syncFail'), 'error')
    }
  }
</script>

<template>
  <div>
    <div class="d-flex align-center flex-wrap ga-2 mb-1">
      <div>
        <h1 class="text-h5">{{ t('driverScoring.title') }}</h1>
        <div class="text-medium-emphasis text-body-2">{{ t('driverScoring.subtitle') }}</div>
      </div>

      <v-spacer />

      <v-select
        v-model="period"
        density="compact"
        hide-details
        :items="periods"
        :label="t('driverScoring.period')"
        max-width="200"
      />

      <template v-if="canConfigure">
        <v-btn :loading="syncing" prepend-icon="mdi-cloud-download-outline" variant="tonal" @click="sync">{{ t('driverScoring.sync') }}</v-btn>
        <v-btn color="primary" prepend-icon="mdi-lock-check-outline" variant="tonal" @click="finalizeOpen = true">{{ t('driverScoring.finalize') }}</v-btn>
      </template>
    </div>

    <v-tabs v-model="tab" class="my-3" color="primary">
      <v-tab prepend-icon="mdi-podium" value="ranking">{{ t('driverScoring.tabRanking') }}</v-tab>
      <v-tab prepend-icon="mdi-clipboard-check-outline" value="events">{{ t('driverScoring.tabEvents') }}</v-tab>
      <v-tab prepend-icon="mdi-scale-balance" value="appeals">{{ t('driverScoring.appeal.tab') }}</v-tab>
      <v-tab prepend-icon="mdi-tune-variant" value="config">{{ t('driverScoring.tabConfig') }}</v-tab>
    </v-tabs>

    <RankingTab v-if="tab === 'ranking'" :key="`r${refreshKey}${period}`" :period="period" @open-events="tab = 'events'" />
    <EventsTab v-else-if="tab === 'events'" :key="`e${refreshKey}${period}`" :period="period" />
    <AppealsTab v-else-if="tab === 'appeals'" :key="`a${refreshKey}`" />
    <ConfigTab v-else :key="`c${refreshKey}`" @saved="notify" />

    <ConfirmDialog
      v-model="finalizeOpen"
      :message="t('driverScoring.finalizeText', { period })"
      :title="t('driverScoring.finalizeTitle')"
      @confirm="confirmFinalize"
    />

    <v-snackbar v-model="snack.show" :color="snack.color" timeout="4000">{{ snack.text }}</v-snackbar>
  </div>
</template>
