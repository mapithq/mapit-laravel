<?php

/** A route name built by the app: `panelRoute('reports.index')` is `panel.reports.index`. */
function panelRoute(string $page): string
{
    return route('panel.'.$page);
}
