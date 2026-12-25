import type { ServiceHealth } from '../types'

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? 'http://localhost:8000/api/v1'

export async function fetchCoreHealth(): Promise<ServiceHealth> {
  const response = await fetch(`${API_BASE_URL}/health`)
  if (!response.ok) {
    throw new Error(`Core health check failed with status ${response.status}`)
  }
  return response.json() as Promise<ServiceHealth>
}
