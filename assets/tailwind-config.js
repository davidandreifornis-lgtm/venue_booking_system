// Shared Tailwind (CDN) theme so utility classes use the same palette as assets/css/tokens.css.
// Legacy token names (paper, ink, muted, rule, accent, clay) are kept so every page follows the new palette.
tailwind.config = {
  theme: {
    extend: {
      fontFamily: {
        sans: ['Inter', 'ui-sans-serif', 'system-ui', '-apple-system', 'Segoe UI', 'Roboto', 'sans-serif'],
        display: ['Inter', 'ui-sans-serif', 'system-ui', 'sans-serif'],
      },
      colors: {
        paper: '#ffffff',
        ink: '#1e293b',
        muted: '#64748b',
        rule: '#e2e8f0',
        accent: '#2563eb',
        'accent-soft': '#eff6ff',
        clay: '#dc2626',
        brand: { 900: '#1e3a8a', 800: '#1e40af', 600: '#2563eb', 500: '#3b82f6', 100: '#dbeafe', 50: '#eff6ff', 25: '#f5f9ff' },
      },
      borderRadius: { DEFAULT: '6px', sm: '4px' },
      boxShadow: { card: '0 1px 2px rgba(15,23,42,0.05)' },
    },
  },
};
