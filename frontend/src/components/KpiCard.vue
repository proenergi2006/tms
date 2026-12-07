<script setup>
  // Kartu KPI dashboard: nilai besar, keterangan target/subteks, ikon; `alert` menandai kartu bermasalah (merah muda).
  defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], default: '—' },
    sub: { type: String, default: '' },
    icon: { type: String, default: '' },
    color: { type: String, default: 'primary' },
    alert: { type: Boolean, default: false },
    clickable: { type: Boolean, default: false },
  })
</script>

<template>
  <v-card :class="['kpi-card', { 'kpi-card--alert': alert, 'kpi-card--click': clickable }]" variant="elevated">
    <div class="kpi-card__bar" :class="`bg-${alert ? 'error' : color}`" />

    <div class="d-flex align-start pa-3 ga-3">
      <v-avatar
        v-if="icon"
        class="kpi-card__icon"
        :color="alert ? 'error' : color"
        rounded="lg"
        size="42"
        variant="tonal"
      ><v-icon :icon="icon" size="24" /></v-avatar>

      <div class="min-w-0">
        <div class="text-caption text-medium-emphasis text-truncate">{{ label }}</div>
        <div class="kpi-card__value font-weight-bold" :class="alert ? 'text-error' : ''">{{ value }}</div>
        <div v-if="sub" class="text-caption text-medium-emphasis">{{ sub }}</div>
      </div>
    </div>
  </v-card>
</template>

<style scoped>
.kpi-card {
  border-radius: 14px !important;
  height: 100%;
  overflow: hidden;
  position: relative;
  transition: transform 0.15s, box-shadow 0.15s;
}

.kpi-card:hover {
  transform: translateY(-2px);
}

.kpi-card__bar {
  height: 3px;
  left: 0;
  opacity: 0.85;
  position: absolute;
  top: 0;
  width: 100%;
}

.kpi-card__value {
  font-size: 1.65rem;
  line-height: 1.2;
}

.kpi-card--alert {
  background: rgba(var(--v-theme-error), 0.07) !important;
  border: 1px solid rgba(var(--v-theme-error), 0.35);
}

.kpi-card--click {
  cursor: pointer;
}

.min-w-0 {
  min-width: 0;
}
</style>
