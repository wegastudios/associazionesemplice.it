<?php

namespace Tests\Feature\Site;

use Illuminate\Pagination\LengthAwarePaginator;
use Tests\SiteTestCase;

class PaginationViewTest extends SiteTestCase
{
    public function test_pagination_uses_the_site_style_and_not_the_tailwind_markup(): void
    {
        $page = new LengthAwarePaginator(range(1, 30), 90, 30, 2, ['path' => 'https://supporto.test/admin/ticket']);

        $html = (string) $page->links();

        $this->assertStringContainsString('class="pager"', $html);
        $this->assertStringContainsString('Pagina 2 di 3', $html);
        $this->assertStringContainsString('page=1', $html);
        $this->assertStringContainsString('page=3', $html);
        $this->assertStringNotContainsString('<svg', $html);
    }

    public function test_no_pagination_for_a_single_page(): void
    {
        $page = new LengthAwarePaginator([1], 1, 30, 1, ['path' => 'https://supporto.test/x']);

        $this->assertSame('', trim((string) $page->links()));
    }

    public function test_first_and_last_page_show_a_disabled_button(): void
    {
        $first = (string) (new LengthAwarePaginator(range(1, 30), 60, 30, 1, ['path' => 'https://supporto.test/x']))->links();

        $this->assertStringContainsString('disabled>Precedente', $first);
        $this->assertStringContainsString('rel="next"', $first);
    }
}
