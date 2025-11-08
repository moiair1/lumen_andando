<template>
<div class="min-h-screen bg-gray-50">
  <!-- Header -->
  <div class="bg-white shadow">
    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
      <h1 class="text-3xl font-bold text-gray-900">Dashboard Sincronización</h1>
      <p class="mt-2 text-sm text-gray-600">
        <span :class="datos?.data?.estado_general === 'OK' ? 'text-green-600' : 'text-red-600'">
          ● Estado: {{ datos?.data?.estado_general || 'Cargando...' }}
        </span>
      </p>
    </div>
  </div>

  <!-- Main Content -->
  <div class="max-w-7xl mx-auto py-6 sm:px-6 lg:px-8">
    
    <!-- Stock por Sucursal -->
    <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-8">
      <div class="bg-blue-500 text-white p-6 rounded-lg shadow">
        <p class="text-sm opacity-90">LUA</p>
        <p class="text-3xl font-bold">{{ datos?.data?.stock_por_sucursal?.LUA || 0 }}</p>
      </div>
      <div class="bg-green-500 text-white p-6 rounded-lg shadow">
        <p class="text-sm opacity-90">SOCHI</p>
        <p class="text-3xl font-bold">{{ datos?.data?.stock_por_sucursal?.SOCHI || 0 }}</p>
      </div>
      <div class="bg-purple-500 text-white p-6 rounded-lg shadow">
        <p class="text-sm opacity-90">M6</p>
        <p class="text-3xl font-bold">{{ datos?.data?.stock_por_sucursal?.M6 || 0 }}</p>
      </div>
      <div class="bg-orange-500 text-white p-6 rounded-lg shadow">
        <p class="text-sm opacity-90">TOTAL</p>
        <p class="text-3xl font-bold">{{ datos?.data?.stock_total || 0 }}</p>
      </div>
    </div>

    <!-- Bajo Stock Alert -->
    <div v-if="datos?.data?.bajo_stock?.length > 0" class="bg-red-50 border-l-4 border-red-500 p-4 mb-8">
      <p class="text-red-800 font-bold">⚠️ Bajo Stock Detectado</p>
      <div class="mt-2 grid grid-cols-1 md:grid-cols-3 gap-2">
        <div v-for="item in datos.data.bajo_stock" :key="item.sku" class="text-sm text-red-700">
          <span class="font-mono">{{ item.sku }}</span>: {{ item.cantidad }} unidades
        </div>
      </div>
    </div>

    <!-- Últimas Transacciones -->
    <div class="bg-white rounded-lg shadow">
      <div class="px-6 py-4 border-b border-gray-200">
        <h2 class="text-xl font-bold text-gray-900">Últimas Transacciones</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full">
          <thead class="bg-gray-100 border-b border-gray-200">
            <tr>
              <th class="px-6 py-3 text-left text-sm font-semibold text-gray-900">Hora</th>
              <th class="px-6 py-3 text-left text-sm font-semibold text-gray-900">SKU</th>
              <th class="px-6 py-3 text-left text-sm font-semibold text-gray-900">Sucursal</th>
              <th class="px-6 py-3 text-center text-sm font-semibold text-gray-900">Cantidad</th>
              <th class="px-6 py-3 text-left text-sm font-semibold text-gray-900">Usuario</th>
              <th class="px-6 py-3 text-left text-sm font-semibold text-gray-900">Estado</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!datos?.data?.ultimas_transacciones?.length" class="border-b">
              <td colspan="6" class="px-6 py-4 text-center text-gray-500">
                No hay transacciones
              </td>
            </tr>
            <tr v-for="trans in datos?.data?.ultimas_transacciones" :key="trans.id" class="border-b hover:bg-gray-50">
              <td class="px-6 py-4 text-sm text-gray-900">{{ formatarHora(trans.timestamp) }}</td>
              <td class="px-6 py-4 text-sm font-mono text-gray-900">{{ trans.sku }}</td>
              <td class="px-6 py-4 text-sm text-gray-900">{{ trans.sucursal }}</td>
              <td class="px-6 py-4 text-sm text-center font-bold" :class="trans.qty < 0 ? 'text-red-600' : 'text-green-600'">
                {{ trans.qty > 0 ? '+' : '' }}{{ trans.qty }}
              </td>
              <td class="px-6 py-4 text-sm text-gray-600">{{ trans.usuario }}</td>
              <td class="px-6 py-4 text-sm">
                <span :class="[
                  'px-3 py-1 rounded-full text-xs font-semibold',
                  trans.estado === 'SINCRONIZADO' ? 'bg-green-100 text-green-800' :
                  trans.estado === 'PENDIENTE' ? 'bg-yellow-100 text-yellow-800' :
                  trans.estado === 'APLICADO' ? 'bg-blue-100 text-blue-800' :
                  'bg-gray-100 text-gray-800'
                ]">
                  {{ trans.estado }}
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Footer Info -->
    <div class="mt-8 text-center text-sm text-gray-600">
      Última actualización: {{ ultimaActualizacion }}
    </div>
  </div>
</div>
</template>

<script>
import { defineComponent } from 'vue'
import API from '../services/api'

export default defineComponent({
  name: 'Dashboard',
  data() {
    return {
      datos: null,
      ultimaActualizacion: new Date().toLocaleTimeString(),
      cargando: true
    }
  },
  mounted() {
    this.cargarDatos()
    // Actualizar cada 30 segundos
    setInterval(() => this.cargarDatos(), 30000)
  },
  methods: {
    async cargarDatos() {
      try {
        this.datos = await API.get('/dashboard/resumen')
        this.ultimaActualizacion = new Date().toLocaleTimeString()
        this.cargando = false
      } catch (error) {
        console.error('Error cargando datos:', error)
        this.cargando = false
      }
    },
    formatarHora(fecha) {
      if (!fecha) return '-'
      return new Date(fecha).toLocaleTimeString()
    }
  }
})
</script>

<style scoped>
table {
  width: 100%;
  border-collapse: collapse;
}
</style>