@if ($paginator->hasPages())
    <nav class="pager" role="navigation" aria-label="Pagine">
        <span class="muted">Pagina {{ $paginator->currentPage() }} di {{ $paginator->lastPage() }}</span>
        <span class="actions">
            @if ($paginator->onFirstPage())
                <button type="button" class="secondary" disabled>Precedente</button>
            @else
                <a class="btn secondary" href="{{ $paginator->previousPageUrl() }}" rel="prev">Precedente</a>
            @endif
            @if ($paginator->hasMorePages())
                <a class="btn secondary" href="{{ $paginator->nextPageUrl() }}" rel="next">Successiva</a>
            @else
                <button type="button" class="secondary" disabled>Successiva</button>
            @endif
        </span>
    </nav>
@endif
