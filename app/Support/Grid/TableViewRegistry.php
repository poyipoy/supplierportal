<?php

namespace App\Support\Grid;

use App\Models\AuthAuditLog;
use App\Models\ExchangeRate;
use App\Models\GaClaim;
use App\Models\HsCodeRule;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Models\MaterialMaster;
use App\Models\PaymentBatch;
use App\Models\PrItem;
use App\Models\User;
use App\Models\UserTableView;
use App\Support\PortalPath;
use Illuminate\Http\Request;

/**
 * Explicit default-deny registry mapping every personalizable `table_key` to its
 * authorized roles/supplier scopes, column allowlists, locked/required columns,
 * and team-view sharing eligibility.
 *
 * Security invariants:
 * - Unknown table keys are always denied (404).
 * - Suppliers are NEVER eligible to create, share, or view `scope=team` views.
 * - Team views are strictly partitioned by `audience` (role-scoped) so one role
 *   can never see another role's team views.
 */
final class TableViewRegistry
{
    /**
     * @var array<string, array{
     *     roles: list<string>,
     *     supplier_scopes: list<string>,
     *     team_eligible: bool,
     *     columns: list<string>,
     *     required_columns: list<string>,
     *     locked_left: list<string>,
     *     locked_right: list<string>,
     *     sortable_columns: list<string>,
     *     filterable_columns: list<string>,
     *     filter_specs: array<string, array{type: string, allowed_values?: list<string>}>,
     * }>
     */
    private const DEFINITIONS = [
        'purchasing.purchase_orders' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'po_number',
                'supplier_name',
                'period_name',
                'pr_reference',
                'remark',
                'total_idr',
                'status',
                'estimated_arrival',
                'actions',
            ],
            'required_columns' => ['po_number', 'actions'],
            'locked_left' => ['po_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'po_number',
                'supplier_name',
                'total_idr',
                'status',
                'estimated_arrival',
                'created_at',
            ],
            'filterable_columns' => [
                'po_number',
                'supplier_name',
                'period_name',
                'pr_reference',
                'remark',
                'total_idr',
                'status',
                'estimated_arrival',
            ],
            'filter_specs' => [
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'period_name' => ['type' => GridColumn::TYPE_TEXT],
                'pr_reference' => ['type' => GridColumn::TYPE_TEXT],
                'remark' => ['type' => GridColumn::TYPE_TEXT],
                'total_idr' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'],
                ],
                'estimated_arrival' => ['type' => GridColumn::TYPE_DATE],
            ],
        ],
        'purchasing.purchase_requisitions' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'pr_number',
                'period_name',
                'creator_name',
                'invited_suppliers_count',
                'item_count',
                'total_kg',
                'notes',
                'status',
                'created_at',
                'actions',
            ],
            'required_columns' => ['pr_number', 'actions'],
            'locked_left' => ['pr_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'pr_number',
                'period_name',
                'creator_name',
                'invited_suppliers_count',
                'item_count',
                'total_kg',
                'notes',
                'status',
                'created_at',
            ],
            'filterable_columns' => [
                'pr_number',
                'period_name',
                'creator_name',
                'invited_suppliers_count',
                'item_count',
                'total_kg',
                'notes',
                'status',
                'created_at',
            ],
            'filter_specs' => [
                'pr_number' => ['type' => GridColumn::TYPE_TEXT],
                'period_name' => ['type' => GridColumn::TYPE_TEXT],
                'creator_name' => ['type' => GridColumn::TYPE_TEXT],
                'invited_suppliers_count' => ['type' => GridColumn::TYPE_NUMBER],
                'item_count' => ['type' => GridColumn::TYPE_NUMBER],
                'total_kg' => ['type' => GridColumn::TYPE_NUMBER],
                'notes' => ['type' => GridColumn::TYPE_TEXT],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['draft', 'submitted', 'rejected', 'bidding', 'completed', 'cancelled'],
                ],
                'created_at' => ['type' => GridColumn::TYPE_DATETIME],
            ],
        ],
        'purchasing.shipments' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'shipment_number',
                'supplier_name',
                'consolidated_pos',
                'items_count',
                'total_qty',
                'actual_weight',
                'shipment_date',
                'estimated_arrival',
                'actual_arrival',
                'missing_documents',
                'status',
                'actions',
            ],
            'required_columns' => ['shipment_number', 'actions'],
            'locked_left' => ['shipment_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'shipment_number',
                'supplier_name',
                'items_count',
                'total_qty',
                'actual_weight',
                'shipment_date',
                'estimated_arrival',
                'actual_arrival',
                'status',
                'created_at',
            ],
            'filterable_columns' => [
                'shipment_number',
                'supplier_name',
                'consolidated_pos',
                'items_count',
                'total_qty',
                'actual_weight',
                'shipment_date',
                'estimated_arrival',
                'actual_arrival',
                'status',
            ],
            'filter_specs' => [
                'shipment_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'consolidated_pos' => ['type' => GridColumn::TYPE_TEXT],
                'items_count' => ['type' => GridColumn::TYPE_NUMBER],
                'total_qty' => ['type' => GridColumn::TYPE_NUMBER],
                'actual_weight' => ['type' => GridColumn::TYPE_NUMBER],
                'shipment_date' => ['type' => GridColumn::TYPE_DATE],
                'estimated_arrival' => ['type' => GridColumn::TYPE_DATE],
                'actual_arrival' => ['type' => GridColumn::TYPE_DATE],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['draft', 'submitted', 'arrived', 'cancelled'],
                ],
            ],
        ],
        'supplier.shipments' => [
            'roles' => ['supplier'],
            'supplier_scopes' => ['import'],
            'team_eligible' => false,
            'columns' => [
                'shipment_number',
                'po_references',
                'supplier_reference',
                'items_count',
                'total_qty',
                'actual_weight',
                'shipment_date',
                'estimated_arrival',
                'missing_documents',
                'status',
                'actions',
            ],
            'required_columns' => ['shipment_number', 'actions'],
            'locked_left' => ['shipment_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'shipment_number',
                'supplier_reference',
                'items_count',
                'total_qty',
                'actual_weight',
                'shipment_date',
                'estimated_arrival',
                'status',
                'created_at',
            ],
            'filterable_columns' => [
                'shipment_number',
                'po_references',
                'supplier_reference',
                'items_count',
                'total_qty',
                'actual_weight',
                'shipment_date',
                'estimated_arrival',
                'status',
            ],
            'filter_specs' => [
                'shipment_number' => ['type' => GridColumn::TYPE_TEXT],
                'po_references' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_reference' => ['type' => GridColumn::TYPE_TEXT],
                'items_count' => ['type' => GridColumn::TYPE_NUMBER],
                'total_qty' => ['type' => GridColumn::TYPE_NUMBER],
                'actual_weight' => ['type' => GridColumn::TYPE_NUMBER],
                'shipment_date' => ['type' => GridColumn::TYPE_DATE],
                'estimated_arrival' => ['type' => GridColumn::TYPE_DATE],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['draft', 'submitted', 'arrived', 'cancelled'],
                ],
            ],
        ],
        'supplier.purchase_orders' => [
            'roles' => ['supplier'],
            'supplier_scopes' => ['import'],
            'team_eligible' => false,
            'columns' => [
                'po_number',
                'period_name',
                'pr_reference',
                'remark',
                'total_idr',
                'status',
                'outstanding_breakdown',
                'estimated_arrival',
                'actions',
            ],
            'required_columns' => ['po_number', 'actions'],
            'locked_left' => ['po_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'po_number',
                'period_name',
                'pr_reference',
                'total_idr',
                'status',
                'estimated_arrival',
                'created_at',
            ],
            'filterable_columns' => [
                'po_number',
                'period_name',
                'pr_reference',
                'remark',
                'total_idr',
                'status',
                'estimated_arrival',
            ],
            'filter_specs' => [
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'period_name' => ['type' => GridColumn::TYPE_TEXT],
                'pr_reference' => ['type' => GridColumn::TYPE_TEXT],
                'remark' => ['type' => GridColumn::TYPE_TEXT],
                'total_idr' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'],
                ],
                'estimated_arrival' => ['type' => GridColumn::TYPE_DATE],
            ],
        ],
        'supplier.quotations.period' => [
            'roles' => ['supplier'],
            'supplier_scopes' => ['import'],
            'team_eligible' => false,
            'columns' => [
                'pr_number',
                'updated_at',
                'item_count',
                'status',
                'actions',
            ],
            'required_columns' => ['pr_number', 'actions'],
            'locked_left' => ['pr_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'pr_number',
                'updated_at',
                'item_count',
                'status',
            ],
            'filterable_columns' => [
                'pr_number',
                'updated_at',
                'item_count',
                'status',
            ],
            'filter_specs' => [
                'pr_number' => ['type' => GridColumn::TYPE_TEXT],
                'updated_at' => ['type' => GridColumn::TYPE_DATETIME],
                'item_count' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['unresponded', 'draft', 'revision_requested', 'submitted', 'all_unavailable', 'accepted', 'rejected', 'cancelled'],
                ],
            ],
        ],
        'admin.material_masters' => [
            'roles' => ['admin', 'purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'material_code',
                'raw_category',
                'hs_category',
                'density_profile',
                'manufacturer_scope',
                'status',
                'source_display',
                'updated_at',
                'actions',
            ],
            'required_columns' => ['material_code', 'actions'],
            'locked_left' => ['material_code'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'material_code',
                'raw_category',
                'hs_category',
                'density_profile',
                'manufacturer_scope',
                'status',
                'source_display',
                'updated_at',
            ],
            'filterable_columns' => [
                'material_code',
                'raw_category',
                'hs_category',
                'density_profile',
                'manufacturer_scope',
                'status',
                'updated_at',
            ],
            'filter_specs' => [
                'material_code' => ['type' => GridColumn::TYPE_TEXT],
                'raw_category' => ['type' => GridColumn::TYPE_TEXT],
                'hs_category' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => MaterialMaster::VALID_HS_CATEGORIES,
                ],
                'density_profile' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => MaterialMaster::DENSITY_PROFILES,
                ],
                'manufacturer_scope' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => MaterialMaster::MANUFACTURER_SCOPES,
                ],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['active', 'inactive'],
                ],
                'updated_at' => ['type' => GridColumn::TYPE_DATETIME],
            ],
        ],
        'admin.hs_code_rules' => [
            'roles' => ['admin', 'purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'hs_code',
                'material_category',
                'shape',
                'conditions',
                'priority',
                'status',
                'source_display',
                'updated_at',
                'actions',
            ],
            'required_columns' => ['hs_code', 'actions'],
            'locked_left' => ['hs_code'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'hs_code',
                'material_category',
                'shape',
                'priority',
                'status',
                'updated_at',
            ],
            'filterable_columns' => [
                'hs_code',
                'material_category',
                'shape',
                'priority',
                'status',
                'updated_at',
            ],
            'filter_specs' => [
                'hs_code' => ['type' => GridColumn::TYPE_TEXT],
                'material_category' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => MaterialMaster::VALID_HS_CATEGORIES,
                ],
                'shape' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => PrItem::SHAPES,
                ],
                'priority' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => HsCodeRule::STATUSES,
                ],
                'updated_at' => ['type' => GridColumn::TYPE_DATETIME],
            ],
        ],
        'admin.users' => [
            'roles' => ['admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'name',
                'email',
                'role',
                'status',
                'mfa',
                'created_at',
                'actions',
            ],
            'required_columns' => ['name', 'actions'],
            'locked_left' => ['name'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'name',
                'email',
                'role',
                'status',
                'mfa',
                'created_at',
            ],
            'filterable_columns' => [
                'name',
                'email',
                'role',
                'status',
                'mfa',
                'created_at',
            ],
            'filter_specs' => [
                'name' => ['type' => GridColumn::TYPE_TEXT],
                'email' => ['type' => GridColumn::TYPE_TEXT],
                'role' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['admin', 'purchasing', 'supplier', 'qc', 'accounting', 'finance', 'ga', 'employee'],
                ],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['active', 'inactive'],
                ],
                'mfa' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['enabled', 'disabled'],
                ],
                'created_at' => ['type' => GridColumn::TYPE_DATETIME],
            ],
        ],
        'admin.auth_audit_logs' => [
            'roles' => ['admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'created_at',
                'event',
                'user_name',
                'email_attempted',
                'ip_address',
                'user_agent',
                'metadata',
            ],
            'required_columns' => ['created_at'],
            'locked_left' => ['created_at'],
            'locked_right' => [],
            'sortable_columns' => [
                'created_at',
                'event',
                'email_attempted',
                'ip_address',
            ],
            'filterable_columns' => [
                'created_at',
                'event',
                'user_name',
                'email_attempted',
                'ip_address',
            ],
            'filter_specs' => [
                'created_at' => ['type' => GridColumn::TYPE_DATETIME],
                'event' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => AuthAuditLog::EVENTS,
                ],
                'user_name' => ['type' => GridColumn::TYPE_TEXT],
                'email_attempted' => ['type' => GridColumn::TYPE_TEXT],
                'ip_address' => ['type' => GridColumn::TYPE_TEXT],
            ],
        ],
        'purchasing.comparison.vs_best' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'material_name',
                'dimensions',
                'current_price',
                'best_price',
                'diff_per_kg',
                'potential_difference',
                'status',
                'actions',
            ],
            'required_columns' => ['material_name', 'actions'],
            'locked_left' => ['material_name'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'material_name',
                'dimensions',
                'current_price',
                'best_price',
                'diff_per_kg',
                'potential_difference',
                'status',
            ],
            'filterable_columns' => [
                'material_name',
                'current_price',
                'best_price',
                'diff_per_kg',
                'potential_difference',
                'status',
            ],
            'filter_specs' => [
                'material_name' => ['type' => GridColumn::TYPE_TEXT],
                'current_price' => ['type' => GridColumn::TYPE_NUMBER],
                'best_price' => ['type' => GridColumn::TYPE_NUMBER],
                'diff_per_kg' => ['type' => GridColumn::TYPE_NUMBER],
                'potential_difference' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['best_price', 'competitive', 'above_history', 'not_applicable'],
                ],
            ],
        ],
        'purchasing.claims.action_needed' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'po_number',
                'supplier_name',
                'inspection_date',
                'status',
                'actions',
            ],
            'required_columns' => ['po_number', 'actions'],
            'locked_left' => ['po_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'po_number',
                'status',
            ],
            'filterable_columns' => [
                'po_number',
                'supplier_name',
                'status',
            ],
            'filter_specs' => [
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['claim_needed', 'waiting_qc'],
                ],
            ],
        ],
        'purchasing.claims.history' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'claim_number',
                'po_number',
                'supplier_name',
                'created_at',
                'deadline',
                'status',
                'actions',
            ],
            'required_columns' => ['claim_number', 'actions'],
            'locked_left' => ['claim_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'claim_number',
                'created_at',
                'deadline',
                'status',
            ],
            'filterable_columns' => [
                'claim_number',
                'po_number',
                'supplier_name',
                'created_at',
                'deadline',
                'status',
            ],
            'filter_specs' => [
                'claim_number' => ['type' => GridColumn::TYPE_TEXT],
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'created_at' => ['type' => GridColumn::TYPE_DATETIME],
                'deadline' => ['type' => GridColumn::TYPE_DATE],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['pending', 'in_progress', 'responded', 'resolved', 'escalated', 'rejected', 'closed'],
                ],
            ],
        ],
        'purchasing.periods' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'name',
                'month',
                'year',
                'status',
                'creator_name',
                'actions',
            ],
            'required_columns' => ['name', 'actions'],
            'locked_left' => ['name'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'name',
                'month',
                'year',
                'status',
            ],
            'filterable_columns' => [
                'name',
                'year',
                'status',
                'creator_name',
            ],
            'filter_specs' => [
                'name' => ['type' => GridColumn::TYPE_TEXT],
                'year' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['open', 'closed'],
                ],
                'creator_name' => ['type' => GridColumn::TYPE_TEXT],
            ],
        ],
        'qc.inspections.waiting' => [
            'roles' => ['qc'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'po_number',
                'supplier_name',
                'actual_arrival',
                'item_count',
                'actions',
            ],
            'required_columns' => ['po_number', 'actions'],
            'locked_left' => ['po_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'po_number',
                'actual_arrival',
            ],
            'filterable_columns' => [
                'po_number',
                'supplier_name',
                'actual_arrival',
            ],
            'filter_specs' => [
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'actual_arrival' => ['type' => GridColumn::TYPE_DATE],
            ],
        ],
        'qc.inspections.history' => [
            'roles' => ['qc'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'po_number',
                'supplier_name',
                'inspected_at',
                'status',
                'inspector_name',
                'actions',
            ],
            'required_columns' => ['po_number', 'actions'],
            'locked_left' => ['po_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'inspected_at',
                'status',
            ],
            'filterable_columns' => [
                'po_number',
                'supplier_name',
                'inspected_at',
                'status',
                'inspector_name',
            ],
            'filter_specs' => [
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'inspected_at' => ['type' => GridColumn::TYPE_DATETIME],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['ok', 'ng'],
                ],
                'inspector_name' => ['type' => GridColumn::TYPE_TEXT],
            ],
        ],
        'supplier.claims' => [
            'roles' => ['supplier'],
            'supplier_scopes' => ['import'],
            'team_eligible' => false,
            'columns' => [
                'claim_number',
                'po_number',
                'created_at',
                'deadline',
                'status',
                'actions',
            ],
            'required_columns' => ['claim_number', 'actions'],
            'locked_left' => ['claim_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'claim_number',
                'created_at',
                'deadline',
                'status',
            ],
            'filterable_columns' => [
                'claim_number',
                'po_number',
                'created_at',
                'deadline',
                'status',
            ],
            'filter_specs' => [
                'claim_number' => ['type' => GridColumn::TYPE_TEXT],
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'created_at' => ['type' => GridColumn::TYPE_DATETIME],
                'deadline' => ['type' => GridColumn::TYPE_DATE],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['pending', 'in_progress', 'responded', 'resolved', 'escalated', 'rejected', 'closed'],
                ],
            ],
        ],
        'supplier.price_history' => [
            'roles' => ['supplier'],
            'supplier_scopes' => ['import'],
            'team_eligible' => false,
            'columns' => [
                'material_name',
                'currency',
                'total_quotations',
                'latest_price',
                'last_submitted_at',
                'latest_status',
                'actions',
            ],
            'required_columns' => ['material_name', 'actions'],
            'locked_left' => ['material_name'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'material_name',
                'currency',
                'total_quotations',
                'latest_price',
                'last_submitted_at',
                'latest_status',
            ],
            'filterable_columns' => [
                'material_name',
                'currency',
                'total_quotations',
                'latest_price',
                'last_submitted_at',
                'latest_status',
            ],
            'filter_specs' => [
                'material_name' => ['type' => GridColumn::TYPE_TEXT],
                'currency' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ExchangeRate::CURRENCIES,
                ],
                'total_quotations' => ['type' => GridColumn::TYPE_NUMBER],
                'latest_price' => ['type' => GridColumn::TYPE_NUMBER],
                'last_submitted_at' => ['type' => GridColumn::TYPE_DATETIME],
                'latest_status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['submitted', 'accepted', 'rejected'],
                ],
            ],
        ],
        'local_procurement.goods_receipts' => [
            'roles' => ['finance', 'purchasing', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'gr_number',
                'gr_date',
                'description',
                'qty',
                'uom',
                'status',
                'invoice',
                'document',
                'source',
                'actions',
            ],
            'required_columns' => ['gr_number', 'actions'],
            'locked_left' => ['gr_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'gr_number',
                'gr_date',
                'description',
                'qty',
                'uom',
                'status',
                'source',
            ],
            'filterable_columns' => [
                'gr_number',
                'gr_date',
                'description',
                'qty',
                'uom',
                'status',
                'source',
            ],
            'filter_specs' => [
                'gr_number' => ['type' => GridColumn::TYPE_TEXT],
                'gr_date' => ['type' => GridColumn::TYPE_DATE],
                'description' => ['type' => GridColumn::TYPE_TEXT],
                'qty' => ['type' => GridColumn::TYPE_NUMBER],
                'uom' => ['type' => GridColumn::TYPE_TEXT],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        LocalGoodsReceipt::STATUS_AVAILABLE,
                        LocalGoodsReceipt::STATUS_RESERVED,
                        LocalGoodsReceipt::STATUS_INVOICED,
                        LocalGoodsReceipt::STATUS_CANCELLED,
                    ],
                ],
                'source' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['MANUAL', 'IMPORT'],
                ],
            ],
        ],
        'local_supplier.goods_receipts' => [
            'roles' => ['supplier'],
            'supplier_scopes' => ['local'],
            'team_eligible' => false,
            'columns' => [
                'gr_number',
                'gr_date',
                'description',
                'qty',
                'uom',
                'status',
                'invoice',
                'document',
            ],
            'required_columns' => ['gr_number'],
            'locked_left' => ['gr_number'],
            'locked_right' => [],
            'sortable_columns' => [
                'gr_number',
                'gr_date',
                'description',
                'qty',
                'uom',
                'status',
            ],
            'filterable_columns' => [
                'gr_number',
                'gr_date',
                'description',
                'qty',
                'uom',
                'status',
            ],
            'filter_specs' => [
                'gr_number' => ['type' => GridColumn::TYPE_TEXT],
                'gr_date' => ['type' => GridColumn::TYPE_DATE],
                'description' => ['type' => GridColumn::TYPE_TEXT],
                'qty' => ['type' => GridColumn::TYPE_NUMBER],
                'uom' => ['type' => GridColumn::TYPE_TEXT],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        LocalGoodsReceipt::STATUS_AVAILABLE,
                        LocalGoodsReceipt::STATUS_RESERVED,
                        LocalGoodsReceipt::STATUS_INVOICED,
                    ],
                ],
            ],
        ],
        'accounting.local_invoices' => [
            'roles' => ['accounting', 'finance', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'submission_number',
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'status',
                'payment_term',
                'due_date',
                'scheduled_payment_date',
                'actions',
            ],
            'required_columns' => ['submission_number', 'actions'],
            'locked_left' => ['submission_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'submission_number',
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'status',
                'payment_term',
                'due_date',
                'scheduled_payment_date',
            ],
            'filterable_columns' => [
                'submission_number',
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'status',
                'payment_term',
                'due_date',
                'scheduled_payment_date',
            ],
            'filter_specs' => [
                'submission_number' => ['type' => GridColumn::TYPE_TEXT],
                'invoice_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'submitted_at' => ['type' => GridColumn::TYPE_DATETIME],
                'invoice_amount' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => LocalInvoice::STATUSES,
                ],
                'payment_term' => ['type' => GridColumn::TYPE_NUMBER],
                'due_date' => ['type' => GridColumn::TYPE_DATE],
                'scheduled_payment_date' => ['type' => GridColumn::TYPE_DATE],
            ],
        ],
        'finance.local_invoices' => [
            'roles' => ['finance', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'payment_term',
                'due_date',
                'status',
                'actions',
            ],
            'required_columns' => ['invoice_number', 'actions'],
            'locked_left' => ['invoice_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'payment_term',
                'due_date',
                'status',
            ],
            'filterable_columns' => [
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'payment_term',
                'due_date',
                'status',
            ],
            'filter_specs' => [
                'invoice_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'submitted_at' => ['type' => GridColumn::TYPE_DATETIME],
                'invoice_amount' => ['type' => GridColumn::TYPE_NUMBER],
                'payment_term' => ['type' => GridColumn::TYPE_NUMBER],
                'due_date' => ['type' => GridColumn::TYPE_DATE],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => LocalInvoice::STATUSES,
                ],
            ],
        ],
        'finance.master_invoices' => [
            'roles' => ['finance', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'payment_term',
                'due_date',
                'scheduled_payment_date',
                'status',
                'actions',
            ],
            'required_columns' => ['invoice_number', 'actions'],
            'locked_left' => ['invoice_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'payment_term',
                'due_date',
                'scheduled_payment_date',
                'status',
            ],
            'filterable_columns' => [
                'invoice_number',
                'supplier_name',
                'submitted_at',
                'invoice_amount',
                'payment_term',
                'due_date',
                'scheduled_payment_date',
                'status',
            ],
            'filter_specs' => [
                'invoice_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'submitted_at' => ['type' => GridColumn::TYPE_DATETIME],
                'invoice_amount' => ['type' => GridColumn::TYPE_NUMBER],
                'payment_term' => ['type' => GridColumn::TYPE_NUMBER],
                'due_date' => ['type' => GridColumn::TYPE_DATE],
                'scheduled_payment_date' => ['type' => GridColumn::TYPE_DATE],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => LocalInvoice::STATUSES,
                ],
            ],
        ],
        'local_supplier.invoices' => [
            'roles' => ['supplier'],
            'supplier_scopes' => ['local'],
            'team_eligible' => false,
            'columns' => [
                'submission_number',
                'invoice_number',
                'submitted_at',
                'invoice_amount',
                'status',
                'payment_term',
                'actions',
            ],
            'required_columns' => ['submission_number', 'actions'],
            'locked_left' => ['submission_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'submission_number',
                'invoice_number',
                'submitted_at',
                'invoice_amount',
                'status',
                'payment_term',
            ],
            'filterable_columns' => [
                'submission_number',
                'invoice_number',
                'submitted_at',
                'invoice_amount',
                'status',
                'payment_term',
            ],
            'filter_specs' => [
                'submission_number' => ['type' => GridColumn::TYPE_TEXT],
                'invoice_number' => ['type' => GridColumn::TYPE_TEXT],
                'submitted_at' => ['type' => GridColumn::TYPE_DATETIME],
                'invoice_amount' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => LocalInvoice::STATUSES,
                ],
                'payment_term' => ['type' => GridColumn::TYPE_NUMBER],
            ],
        ],
        'local_procurement.purchase_orders' => [
            'roles' => ['finance', 'purchasing', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'po_number',
                'pr_number',
                'supplier_name',
                'po_date',
                'total_amount',
                'active_gr_count',
                'status',
                'source',
                'actions',
            ],
            'required_columns' => ['po_number', 'actions'],
            'locked_left' => ['po_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'po_number',
                'pr_number',
                'supplier_name',
                'po_date',
                'total_amount',
                'active_gr_count',
                'status',
                'source',
            ],
            'filterable_columns' => [
                'po_number',
                'pr_number',
                'supplier_name',
                'po_date',
                'total_amount',
                'active_gr_count',
                'status',
                'source',
            ],
            'filter_specs' => [
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'pr_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'po_date' => ['type' => GridColumn::TYPE_DATE],
                'total_amount' => ['type' => GridColumn::TYPE_NUMBER],
                'active_gr_count' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        LocalPurchaseOrder::STATUS_OPEN,
                        LocalPurchaseOrder::STATUS_CLOSED,
                        LocalPurchaseOrder::STATUS_CANCELLED,
                    ],
                ],
                'source' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        LocalPurchaseOrder::SOURCE_MANUAL,
                        LocalPurchaseOrder::SOURCE_IMPORT,
                    ],
                ],
            ],
        ],
        'local_supplier.purchase_orders' => [
            'roles' => ['supplier'],
            'supplier_scopes' => ['local'],
            'team_eligible' => false,
            'columns' => [
                'po_number',
                'pr_number',
                'po_date',
                'total_amount',
                'active_gr_count',
                'status',
                'po_document',
                'actions',
            ],
            'required_columns' => ['po_number', 'actions'],
            'locked_left' => ['po_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'po_number',
                'pr_number',
                'po_date',
                'total_amount',
                'active_gr_count',
                'status',
            ],
            'filterable_columns' => [
                'po_number',
                'pr_number',
                'po_date',
                'total_amount',
                'active_gr_count',
                'status',
            ],
            'filter_specs' => [
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'pr_number' => ['type' => GridColumn::TYPE_TEXT],
                'po_date' => ['type' => GridColumn::TYPE_DATE],
                'total_amount' => ['type' => GridColumn::TYPE_NUMBER],
                'active_gr_count' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        LocalPurchaseOrder::STATUS_OPEN,
                        LocalPurchaseOrder::STATUS_CLOSED,
                        LocalPurchaseOrder::STATUS_CANCELLED,
                    ],
                ],
            ],
        ],
        'finance.drp.supplier_candidates' => [
            'roles' => ['finance', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'payee_account',
                'invoice_number',
                'due_date',
                'verification_date',
                'dpp_amount',
                'ppn_amount',
                'total_payment',
            ],
            'required_columns' => ['payee_account'],
            'locked_left' => ['payee_account'],
            'locked_right' => [],
            'sortable_columns' => [
                'payee_account',
                'invoice_number',
                'due_date',
                'verification_date',
                'dpp_amount',
                'ppn_amount',
                'total_payment',
            ],
            'filterable_columns' => [
                'payee_account',
                'invoice_number',
                'due_date',
                'verification_date',
                'dpp_amount',
                'ppn_amount',
            ],
            'filter_specs' => [
                'payee_account' => ['type' => GridColumn::TYPE_TEXT],
                'invoice_number' => ['type' => GridColumn::TYPE_TEXT],
                'due_date' => ['type' => GridColumn::TYPE_DATE],
                'verification_date' => ['type' => GridColumn::TYPE_DATETIME],
                'dpp_amount' => ['type' => GridColumn::TYPE_NUMBER],
                'ppn_amount' => ['type' => GridColumn::TYPE_NUMBER],
            ],
        ],
        'finance.drp.supplier_batches' => [
            'roles' => ['finance', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'batch_number',
                'created_at',
                'groups_count',
                'total_subtotal',
                'total_bank_fee',
                'status',
                'actions',
            ],
            'required_columns' => ['batch_number', 'actions'],
            'locked_left' => ['batch_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'batch_number',
                'created_at',
                'groups_count',
                'total_subtotal',
                'total_bank_fee',
                'status',
            ],
            'filterable_columns' => [
                'batch_number',
                'created_at',
                'groups_count',
                'total_subtotal',
                'total_bank_fee',
                'status',
            ],
            'filter_specs' => [
                'batch_number' => ['type' => GridColumn::TYPE_TEXT],
                'created_at' => ['type' => GridColumn::TYPE_DATETIME],
                'groups_count' => ['type' => GridColumn::TYPE_NUMBER],
                'total_subtotal' => ['type' => GridColumn::TYPE_NUMBER],
                'total_bank_fee' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        PaymentBatch::STATUS_DRAFT,
                        PaymentBatch::STATUS_FINALIZED,
                        PaymentBatch::STATUS_PARTIALLY_PAID,
                        PaymentBatch::STATUS_PAID,
                        PaymentBatch::STATUS_CANCELLED,
                    ],
                ],
            ],
        ],
        'finance.drp.ga_candidates' => [
            'roles' => ['finance', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'payee_account',
                'claim_number',
                'claim_type',
                'verification_date',
                'amount',
            ],
            'required_columns' => ['payee_account'],
            'locked_left' => ['payee_account'],
            'locked_right' => [],
            'sortable_columns' => [
                'payee_account',
                'claim_number',
                'claim_type',
                'verification_date',
                'amount',
            ],
            'filterable_columns' => [
                'payee_account',
                'claim_number',
                'claim_type',
                'verification_date',
                'amount',
            ],
            'filter_specs' => [
                'payee_account' => ['type' => GridColumn::TYPE_TEXT],
                'claim_number' => ['type' => GridColumn::TYPE_TEXT],
                'claim_type' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => GaClaim::CLAIM_TYPES,
                ],
                'verification_date' => ['type' => GridColumn::TYPE_DATETIME],
                'amount' => ['type' => GridColumn::TYPE_NUMBER],
            ],
        ],
        'finance.drp.ga_batches' => [
            'roles' => ['finance', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'batch_number',
                'created_at',
                'groups_count',
                'total_subtotal',
                'status',
                'actions',
            ],
            'required_columns' => ['batch_number', 'actions'],
            'locked_left' => ['batch_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'batch_number',
                'created_at',
                'groups_count',
                'total_subtotal',
                'status',
            ],
            'filterable_columns' => [
                'batch_number',
                'created_at',
                'groups_count',
                'total_subtotal',
                'status',
            ],
            'filter_specs' => [
                'batch_number' => ['type' => GridColumn::TYPE_TEXT],
                'created_at' => ['type' => GridColumn::TYPE_DATETIME],
                'groups_count' => ['type' => GridColumn::TYPE_NUMBER],
                'total_subtotal' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        PaymentBatch::STATUS_DRAFT,
                        PaymentBatch::STATUS_FINALIZED,
                        PaymentBatch::STATUS_PARTIALLY_PAID,
                        PaymentBatch::STATUS_PAID,
                        PaymentBatch::STATUS_CANCELLED,
                    ],
                ],
            ],
        ],
        'finance.drp.paid' => [
            'roles' => ['finance', 'admin'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'batch_number',
                'batch_type',
                'groups_count',
                'total_net_amount',
                'status',
                'payment_info',
                'actions',
            ],
            'required_columns' => ['batch_number', 'actions'],
            'locked_left' => ['batch_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'batch_number',
                'batch_type',
                'groups_count',
                'total_net_amount',
                'status',
                'finalized_at',
                'paid_at',
            ],
            'filterable_columns' => [
                'batch_number',
                'batch_type',
                'groups_count',
                'total_net_amount',
                'status',
            ],
            'filter_specs' => [
                'batch_number' => ['type' => GridColumn::TYPE_TEXT],
                'batch_type' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        PaymentBatch::TYPE_SUPPLIER,
                        PaymentBatch::TYPE_GA,
                    ],
                ],
                'groups_count' => ['type' => GridColumn::TYPE_NUMBER],
                'total_net_amount' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => [
                        PaymentBatch::STATUS_DRAFT,
                        PaymentBatch::STATUS_FINALIZED,
                        PaymentBatch::STATUS_PARTIALLY_PAID,
                        PaymentBatch::STATUS_PAID,
                    ],
                ],
            ],
        ],
        'purchasing.po.consolidate_awards' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'pr_number',
                'material',
                'supplier',
                'qty',
                'order_qty',
                'weight',
                'unit_price',
                'amount',
                'logistics',
            ],
            'required_columns' => ['pr_number', 'material'],
            'locked_left' => ['pr_number'],
            'locked_right' => [],
            'sortable_columns' => [
                'pr_number',
                'material',
                'supplier',
                'qty',
                'weight',
                'unit_price',
                'amount',
                'logistics',
            ],
            'filterable_columns' => [
                'pr_number',
                'material',
                'supplier',
                'qty',
                'unit_price',
                'logistics',
            ],
            'filter_specs' => [
                'pr_number' => ['type' => GridColumn::TYPE_TEXT],
                'material' => ['type' => GridColumn::TYPE_TEXT],
                'supplier' => ['type' => GridColumn::TYPE_TEXT],
                'qty' => ['type' => GridColumn::TYPE_NUMBER],
                'unit_price' => ['type' => GridColumn::TYPE_NUMBER],
                'logistics' => ['type' => GridColumn::TYPE_TEXT],
            ],
        ],
    ];

    public static function exists(string $tableKey): bool
    {
        return isset(self::DEFINITIONS[$tableKey]);
    }

    /**
     * @return array{
     *     roles: list<string>,
     *     supplier_scopes: list<string>,
     *     team_eligible: bool,
     *     columns: list<string>,
     *     required_columns: list<string>,
     *     locked_left: list<string>,
     *     locked_right: list<string>,
     *     sortable_columns: list<string>,
     *     filterable_columns: list<string>,
     *     filter_specs: array<string, array{type: string, allowed_values?: list<string>}>,
     * }|null
     */
    public static function definition(string $tableKey): ?array
    {
        return self::DEFINITIONS[$tableKey] ?? null;
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public static function canAccess(User $user, string $tableKey): bool
    {
        $definition = self::definition($tableKey);
        if ($definition === null) {
            return false;
        }

        if (! $user->isAuthenticationEligible()) {
            return false;
        }

        if (! in_array((string) $user->role, $definition['roles'], true)) {
            return false;
        }

        // Fail closed for supplier actors: any supplier-accessible table MUST explicitly declare
        // at least one supplier_scope and the actor must hold a matching scope.
        if ($user->isSupplier()) {
            if ($definition['supplier_scopes'] === []) {
                return false;
            }
            foreach ($definition['supplier_scopes'] as $scope) {
                if ($user->hasSupplierScope($scope)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    public static function canShareTeam(User $user, string $tableKey): bool
    {
        if ($user->isSupplier() || str_starts_with($tableKey, 'supplier.') || str_starts_with($tableKey, 'local_supplier.')) {
            return false;
        }

        $definition = self::definition($tableKey);
        if ($definition === null || ! $definition['team_eligible']) {
            return false;
        }

        return self::canAccess($user, $tableKey);
    }

    public static function audienceFor(User $user, string $tableKey): ?string
    {
        if (! self::canShareTeam($user, $tableKey)) {
            return null;
        }

        $role = strtolower(trim((string) $user->role));
        if ($role === '' || preg_match('/\A[a-z0-9_]{1,32}\z/', $role) !== 1) {
            return null;
        }

        return 'role:'.$role;
    }

    /**
     * Defensively strip any stale column keys when presenting stored state to the frontend.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function sanitizeStateForRead(array $state, string $tableKey): array
    {
        $definition = self::definition($tableKey);
        if ($definition === null) {
            return [];
        }

        $allowedColumns = $definition['columns'];
        $requiredColumns = $definition['required_columns'];
        $lockedRight = $definition['locked_right'];
        $sortableColumns = $definition['sortable_columns'];
        $filterableColumns = $definition['filterable_columns'];
        $filterSpecs = $definition['filter_specs'];
        $clean = [];

        if (isset($state['columns_order']) && is_array($state['columns_order'])) {
            $order = array_values(array_unique(array_filter(
                $state['columns_order'],
                static fn (mixed $col): bool => is_string($col) && in_array($col, $allowedColumns, true),
            )));
            if ($order !== []) {
                $clean['columns_order'] = $order;
            }
        }

        if (isset($state['columns_visible']) && is_array($state['columns_visible'])) {
            $visible = array_values(array_unique(array_filter(
                $state['columns_visible'],
                static fn (mixed $col): bool => is_string($col) && in_array($col, $allowedColumns, true),
            )));
            foreach ($requiredColumns as $req) {
                if (! in_array($req, $visible, true)) {
                    $visible[] = $req;
                }
            }
            if ($visible !== []) {
                $clean['columns_visible'] = $visible;
            }
        }

        if (isset($state['columns_widths']) && is_array($state['columns_widths'])) {
            $widths = [];
            foreach ($state['columns_widths'] as $col => $width) {
                if (
                    is_string($col)
                    && in_array($col, $allowedColumns, true)
                    && is_int($width)
                    && $width >= UserTableView::MIN_COLUMN_WIDTH
                    && $width <= UserTableView::MAX_COLUMN_WIDTH
                ) {
                    $widths[$col] = $width;
                }
            }
            if ($widths !== []) {
                $clean['columns_widths'] = $widths;
            }
        }

        if (isset($state['pinned_left']) && is_array($state['pinned_left'])) {
            $pinned = array_values(array_unique(array_filter(
                $state['pinned_left'],
                static fn (mixed $col): bool => is_string($col)
                    && in_array($col, $allowedColumns, true)
                    && ! in_array($col, $lockedRight, true),
            )));
            $clean['pinned_left'] = array_slice($pinned, 0, UserTableView::MAX_PINNED_LEFT);
        }

        if (isset($state['page_length']) && is_int($state['page_length']) && in_array($state['page_length'], GridRequest::ALLOWED_PAGE_SIZES, true)) {
            $clean['page_length'] = $state['page_length'];
        }

        if (isset($state['sort']) && is_array($state['sort'])) {
            $sort = [];
            $seen = [];
            foreach ($state['sort'] as $entry) {
                if (! is_array($entry) || ! isset($entry['col'], $entry['dir'])) {
                    continue;
                }
                if (! is_string($entry['col']) || ! in_array($entry['col'], $sortableColumns, true)) {
                    continue;
                }
                if (! in_array($entry['dir'], ['asc', 'desc'], true) || isset($seen[$entry['col']])) {
                    continue;
                }
                $seen[$entry['col']] = true;
                $sort[] = ['col' => $entry['col'], 'dir' => $entry['dir']];
                if (count($sort) >= GridRequest::MAX_SORT_COLUMNS) {
                    break;
                }
            }
            $clean['sort'] = $sort;
        }

        if (isset($state['qbe_filters']) && is_array($state['qbe_filters'])) {
            $filters = [];
            foreach ($state['qbe_filters'] as $col => $criterion) {
                if (! is_string($col) || ! in_array($col, $filterableColumns, true) || ! is_array($criterion)) {
                    continue;
                }
                $spec = $filterSpecs[$col] ?? ['type' => GridColumn::TYPE_TEXT];
                $sanitized = TableViewStateValidator::sanitizeCriterionForSpec($criterion, $spec);
                if ($sanitized === null) {
                    continue;
                }
                $filters[$col] = $sanitized;
                if (count($filters) >= GridRequest::MAX_FILTERS) {
                    break;
                }
            }
            $clean['qbe_filters'] = $filters;
        }

        if (
            isset($state['mmt_split_ratio'])
            && is_int($state['mmt_split_ratio'])
            && $state['mmt_split_ratio'] >= UserTableView::MIN_MMT_SPLIT_RATIO
            && $state['mmt_split_ratio'] <= UserTableView::MAX_MMT_SPLIT_RATIO
        ) {
            $clean['mmt_split_ratio'] = $state['mmt_split_ratio'];
        }

        if (isset($state['mmt_orientation']) && is_string($state['mmt_orientation']) && in_array($state['mmt_orientation'], UserTableView::MMT_ORIENTATIONS, true)) {
            $clean['mmt_orientation'] = $state['mmt_orientation'];
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(UserTableView $view, User $actor, ?Request $request = null): array
    {
        $isOwner = $view->isOwnedBy($actor);
        $updateUrl = PortalPath::routePath('table-views.update', ['tableView' => $view], $request);
        $deleteUrl = PortalPath::routePath('table-views.destroy', ['tableView' => $view], $request);

        $state = self::sanitizeStateForRead(is_array($view->state) ? $view->state : [], $view->table_key);
        if (array_key_exists('qbe_filters', $state) && $state['qbe_filters'] === []) {
            // Preserve JSON object `{}` (never JSON array `[]`) on the wire for empty filter maps.
            $state['qbe_filters'] = new \stdClass;
        }

        return [
            'id' => $view->getRouteKey(),
            'table_key' => $view->table_key,
            'scope' => $view->scope,
            'name' => $view->name,
            'is_default' => $isOwner ? (bool) $view->is_default : false,
            'is_owner' => $isOwner,
            'can_edit' => $isOwner,
            'can_delete' => $isOwner,
            'state' => $state,
            'update_url' => $isOwner ? $updateUrl : null,
            'delete_url' => $isOwner ? $deleteUrl : null,
            'updated_at' => $view->updated_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Build the SSR view personalization payload injected into `<x-ui.ag-grid>` on page render.
     *
     * @return array{
     *     views_endpoint: string|null,
     *     initial_view: array<string, mixed>|null,
     *     saved_views: list<array<string, mixed>>,
     *     can_share_team_views: bool,
     * }
     */
    public static function ssrPayload(?User $user, string $tableKey, ?Request $request = null): array
    {
        if ($user === null || ! self::canAccess($user, $tableKey)) {
            return [
                'views_endpoint' => null,
                'initial_view' => null,
                'saved_views' => [],
                'can_share_team_views' => false,
            ];
        }

        $audience = self::audienceFor($user, $tableKey);
        $views = UserTableView::query()
            ->visibleTo($user, $tableKey, $audience)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $presented = $views
            ->map(static fn (UserTableView $view): array => self::present($view, $user, $request))
            ->values()
            ->all();

        $defaultView = $views->first(
            static fn (UserTableView $view): bool => $view->isOwnedBy($user) && (bool) $view->is_default
        );

        return [
            'views_endpoint' => PortalPath::routePath('table-views.index', ['tableKey' => $tableKey], $request),
            'initial_view' => $defaultView !== null ? self::present($defaultView, $user, $request) : null,
            'saved_views' => $presented,
            'can_share_team_views' => self::canShareTeam($user, $tableKey),
        ];
    }
}
