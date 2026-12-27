console.log('[sortable] importing @wotz/livewire-sortablejs, timestamp:', Date.now());

import './app-shared.js';
import '@wotz/livewire-sortablejs';

console.log('[sortable] import done, timestamp:', Date.now());
console.log('[app] calling Livewire.start(), timestamp:', Date.now());
Livewire.start();
console.log('[app] Livewire.start() returned, timestamp:', Date.now());
