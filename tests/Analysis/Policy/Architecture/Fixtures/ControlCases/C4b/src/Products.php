<?php

declare(strict_types=1);

namespace App\Commerce;

use Attribute;

final class ProductsController
{
    #[Route('/products')]
    public function index(): void {}

    #[Route('/products/search')]
    public function search(SearchRequest $request): SearchResult
    {
        return new SearchResult();
    }

    #[Route('/products/latest')]
    public function latest(): void {}
}

final class SearchRequest {}

final class SearchResult {}

#[Attribute(Attribute::TARGET_METHOD)]
final class Route
{
    public function __construct(public string $path) {}
}
