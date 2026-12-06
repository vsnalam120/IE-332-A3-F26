'use strict';
// Supplied cosmetic navigation aid. Add JavaScript when useful; ordinary
// submitted forms are valid for required searches and filters.
const currentPage = window.location.pathname.split('/').pop() || 'index.php';
for (const link of document.querySelectorAll('nav a')) {
  if (link.getAttribute('href') === currentPage) {
    link.setAttribute('aria-current', 'page');
  }
}
