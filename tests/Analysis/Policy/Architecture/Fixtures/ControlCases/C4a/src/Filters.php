<?php

declare(strict_types=1);

namespace App\Commerce;

final class ListProductsController
{
    public function __invoke(FilterExpressionReader $reader): void {}
}

final class ListFiltersController
{
    public function __invoke(FilterExpressionReader $reader): void {}
}

final class FilterExpressionReader
{
    public function read(): FilterToken
    {
        return new FilterToken();
    }
}

final class FilterToken {}
