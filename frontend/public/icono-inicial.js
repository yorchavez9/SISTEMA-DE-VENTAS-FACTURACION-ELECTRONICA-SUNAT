// Icono de la empresa guardado en la última visita (features/empresa/icono.ts): evita ver el de la plataforma al recargar.
try {
  var icono = JSON.parse(localStorage.getItem('icono-empresa') || 'null')
  if (icono && icono.url) {
    var link = document.querySelector('link[rel="icon"]')
    link.removeAttribute('type')
    link.href = icono.url
  }
} catch {
  // Sin icono guardado: queda el de la plataforma.
}
