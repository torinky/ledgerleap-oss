console.log('[app] module evaluating, timestamp:', Date.now());

import './app-shared.js';

console.log('[app] calling Livewire.start(), timestamp:', Date.now());
Livewire.start();
console.log('[app] Livewire.start() returned, timestamp:', Date.now());
