import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { RouterProvider } from 'react-router'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ThemeProvider } from 'next-themes'
import { isAxiosError } from 'axios'
import { router } from './app/router'
import { SesionProvider } from './features/auth/SesionProvider'
import { Toaster } from './components/ui/sonner'
import { TooltipProvider } from './components/ui/tooltip'
import './index.css'

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      refetchOnWindowFocus: false,
      // No reintentar errores del cliente (4xx): solo fallas de red/servidor.
      retry: (intentos, error) => intentos < 2 && !(isAxiosError(error) && (error.response?.status ?? 500) < 500),
    },
  },
})

// Tras publicar una versión nueva, las páginas de la anterior ya no existen: se recarga para obtenerlas.
window.addEventListener('vite:preloadError', (e) => {
  // Una sola vez por minuto: si el archivo de verdad falta, se muestra el error en vez de recargar sin fin.
  const ultima = Number(sessionStorage.getItem('recarga-version') ?? 0)
  if (Date.now() - ultima < 60_000) return
  e.preventDefault()
  sessionStorage.setItem('recarga-version', String(Date.now()))
  window.location.reload()
})

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <ThemeProvider attribute="class" defaultTheme="system" enableSystem>
      <QueryClientProvider client={queryClient}>
        <SesionProvider>
          <TooltipProvider>
            <RouterProvider router={router} />
          </TooltipProvider>
        </SesionProvider>
        {/* Debajo del header (h-14), para no tapar alertas, tema ni perfil. */}
        <Toaster richColors position="top-right" offset={{ top: 68, right: 16 }} mobileOffset={{ top: 64 }} />
      </QueryClientProvider>
    </ThemeProvider>
  </StrictMode>,
)
