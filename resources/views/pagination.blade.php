{{-- Previous and next page links, for page and cursor (keyset) paginators. No page numbers: lists page by position. --}}
@if ($paginator->hasPages())
    <nav class="pager" aria-label="Pages">
        @if ($paginator->onFirstPage())
            <span></span>
        @else
            <a class="btn btn-ghost" href="{{ $paginator->previousPageUrl() }}" rel="prev"><x-icon name="arrow-left" />Previous</a>
        @endif
        @if ($paginator->hasMorePages())
            <a class="btn btn-ghost" href="{{ $paginator->nextPageUrl() }}" rel="next">Next<x-icon name="arrow-right" /></a>
        @endif
    </nav>
@endif
