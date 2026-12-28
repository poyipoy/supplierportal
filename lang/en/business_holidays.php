<?php

return [
    'title' => 'Office Holidays',
    'subtitle' => 'Days on which the office is closed besides weekends. Coming dates are listed first, then past dates.',
    'fields' => [
        'date' => 'Date',
        'weekday' => 'Day',
        'name' => 'Holiday Name',
        'name_placeholder' => 'Example: Company anniversary',
        'type' => 'Type',
        'office' => 'Office',
        'updated_at' => 'Last Updated',
        'updated_by' => 'Updated By',
    ],
    'types' => [
        'national' => 'National Holiday',
        'joint_leave' => 'Joint Leave',
        'company' => 'Company Holiday',
    ],
    'office' => [
        'closed' => 'Closed',
        'open' => 'Open',
    ],
    'actions' => [
        'add' => 'Add Holiday',
        'edit' => 'Edit Holiday',
        'delete' => 'Delete Holiday',
        'create' => 'Create',
        'save' => 'Save',
        'cancel' => 'Cancel',
    ],
    'dialog' => [
        'supplier_notice' => 'Suppliers with a document delivery scheduled on a date that becomes closed will be notified.',
    ],
    'calendar' => [
        'closed_message' => 'The office is closed on :date (:name).',
        'closed_day' => 'closed: :name',
        'closed_list' => 'Office closed:',
    ],
    'confirm' => [
        'delete_title' => 'Delete holiday?',
        'delete_text' => ':name on :date will be removed, so the office counts as open on that date.',
    ],
    'feedback' => [
        'saved' => 'Holiday saved.',
        'saved_with_impact' => 'Holiday saved. Invoices scheduled on that date: :invoices. Suppliers: :suppliers.',
        'deleted' => 'Holiday deleted.',
    ],
    'validation' => [
        'date_taken' => 'This date already has a holiday. Edit that row instead.',
    ],
    'empty' => [
        'title' => 'No holidays listed',
        'body' => 'Add a holiday to mark a day on which the office is closed.',
    ],
    'search' => [
        'label' => 'Search holidays',
        'placeholder' => 'Search holiday name',
    ],
];
