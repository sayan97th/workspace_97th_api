<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Widget data
    |--------------------------------------------------------------------------
    |
    | Limits of `GET .../widget-data`, the payload every dashboard widget and
    | board Chart tab reads. Items stream out in chunks, so memory stays flat
    | whatever the board size: the limits only cap what a browser receives.
    |
    */

    'widget_data' => [
        // Items one dashboard (or board Chart/Dashboard tab) sends across all its boards.
        'max_items' => (int) env('DASHBOARD_WIDGET_MAX_ITEMS', 50000),

        // Subitems one board sends, for charts on a "Subitems of" X-axis.
        'max_subitems' => (int) env('DASHBOARD_WIDGET_MAX_SUBITEMS', 50000),

        // Items read (with their values) per query while streaming.
        'chunk_size' => (int) env('DASHBOARD_WIDGET_CHUNK_SIZE', 1000),
    ],

];
