<?php

use App\Support\DataTables\SafeEloquentDataTable;
use App\Support\DataTables\SafeQueryDataTable;
use Yajra\DataTables\ApiResourceDataTable;
use Yajra\DataTables\CollectionDataTable;
use Yajra\DataTables\PaginatorDataTable;

return [
    /*
     * DataTables search options.
     */
    'search' => [
        /*
         * Smart search will enclose search keyword with wildcard string "%keyword%".
         * SQL: column LIKE "%keyword%"
         */
        'smart' => true,

        /*
         * Multi-term search will explode search keyword using spaces resulting into multiple term search.
         */
        'multi_term' => true,

        /*
         * Case insensitive will search the keyword in lower case format.
         * SQL: LOWER(column) LIKE LOWER(keyword)
         */
        'case_insensitive' => true,

        /*
         * Wild card will add "%" in between every characters of the keyword.
         * SQL: column LIKE "%k%e%y%w%o%r%d%"
         */
        'use_wildcards' => false,

        /*
         * Perform a search which starts with the given keyword.
         * SQL: column LIKE "keyword%"
         */
        'starts_with' => false,
    ],

    /*
     * DataTables internal index id response column name.
     */
    'index_column' => 'DT_RowIndex',

    /*
     * List of available builders for DataTables.
     * Custom engines enforce sensitive-column blacklisting and disallow arbitrary
     * un-eager-loaded nested relation traversal across all endpoints.
     */
    'engines' => [
        'eloquent' => SafeEloquentDataTable::class,
        'query' => SafeQueryDataTable::class,
        'collection' => CollectionDataTable::class,
        'paginator' => PaginatorDataTable::class,
        'resource' => ApiResourceDataTable::class,
    ],

    /*
     * DataTables accepted builder to engine mapping.
     */
    'builders' => [
        // Illuminate\Database\Eloquent\Relations\Relation::class => 'eloquent',
        // Illuminate\Database\Eloquent\Builder::class            => 'eloquent',
        // Illuminate\Database\Query\Builder::class               => 'query',
        // Illuminate\Support\Collection::class                   => 'collection',
        // Illuminate\Pagination\LengthAwarePaginator::class      => 'paginator',
    ],

    /*
     * Nulls last sql pattern for PostgreSQL & Oracle.
     */
    'nulls_last_sql' => ':column :direction NULLS LAST',

    /*
     * User friendly message to be displayed on user if error occurs.
     */
    'error' => env('DATATABLES_ERROR', null),

    /*
     * Default columns definition of DataTable utility functions.
     */
    'columns' => [
        /*
         * List of columns hidden/removed on json response.
         */
        'excess' => ['rn', 'row_num'],

        /*
         * List of columns to be escaped. If set to *, all columns are escape.
         */
        'escape' => '*',

        /*
         * List of columns that are allowed to display html content.
         */
        'raw' => ['action'],

        /*
         * List of columns forbidden from being searched or sorted globally.
         */
        'blacklist' => SafeQueryDataTable::SENSITIVE_COLUMNS,

        /*
         * List of columns that are only allowed for search/sort.
         */
        'whitelist' => '*',
    ],

    /*
     * JsonResponse header and options config.
     */
    'json' => [
        'header' => [],
        'options' => 0,
    ],

    /*
     * Default condition to determine if a parameter is a callback or not.
     */
    'callback' => ['$', '$.', 'function'],
];
