<?php

return [
    // Stores whose kiosk takes card payments on its own USB terminal
    // (KIP-43). Comma list of store ids. Empty = off everywhere, and the
    // kiosk checkout behaves exactly as before.
    'terminal_store_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('KIOSK_TERMINAL_STORE_IDS', ''))
    ))),
];
