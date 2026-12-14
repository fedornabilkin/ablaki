<?php
use common\modules\world\support\ListPage;

require dirname(__DIR__, 2) . '/common/modules/world/support/ListPage.php';

foreach ([[0, 0], [1, 1], [20, 1], [21, 2], [40, 2]] as [$total, $pages]) {
    $page = new ListPage(2);
    if ($page->offset() !== 20 || $page->metadata($total) !== [
        'totalCount' => $total, 'pageCount' => $pages, 'currentPage' => 2, 'perPage' => 20,
    ]) throw new RuntimeException("Incorrect world pagination for $total records");
}
echo "PASS empty, exact and partial pages keep the requested number and offset.\n";
