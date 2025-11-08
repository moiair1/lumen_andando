import axios from 'axios'

const API_BASE = 'http://localhost:7000/api'

const api = axios.create({
  baseURL: API_BASE,
  timeout: 30000,
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json'
  }
})

export default {
  async get(endpoint, config = {}) {
    try {
      const response = await api.get(endpoint, config)
      return response.data
    } catch (error) {
      console.error(`Error GET ${endpoint}:`, error.response?.data || error.message)
      throw error
    }
  },

  async post(endpoint, data, config = {}) {
    try {
      const response = await api.post(endpoint, data, config)
      return response.data
    } catch (error) {
      console.error(`Error POST ${endpoint}:`, error.response?.data || error.message)
      throw error
    }
  }
}