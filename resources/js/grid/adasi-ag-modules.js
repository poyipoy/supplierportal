/**
 * Lazy AG Grid Community v36 module registration helper.
 * Extracted from `adasi-ag-grid.js` to keep modules modular and under the 800-line ceiling.
 */

import {
    ModuleRegistry, createGrid as agCreateGrid, themeQuartz,
    ClientSideRowModelModule, ClientSideRowModelApiModule, InfiniteRowModelModule,
    ColumnApiModule, ColumnAutoSizeModule, TextFilterModule, NumberFilterModule,
    DateFilterModule, CustomFilterModule, RowSelectionModule, PinnedRowModule,
    CellStyleModule, RowStyleModule, LocaleModule, ScrollApiModule,
    RenderApiModule, RowApiModule, EventApiModule, ExternalFilterModule, CustomEditorModule, ValidationModule,
} from 'ag-grid-community';

export { agCreateGrid, themeQuartz };

let modulesRegistered = false;

export function registerAdasiAgGridModules() {
    if (modulesRegistered) return;
    modulesRegistered = true;
    const modules = [
        ClientSideRowModelModule, ClientSideRowModelApiModule, InfiniteRowModelModule,
        ColumnApiModule, ColumnAutoSizeModule, TextFilterModule, NumberFilterModule,
        DateFilterModule, CustomFilterModule, RowSelectionModule, PinnedRowModule,
        CellStyleModule, RowStyleModule, LocaleModule, ScrollApiModule, RenderApiModule, RowApiModule,
        // api.addEventListener (edge-to-edge columns, records-mode row patching) throws AG error #200 without it.
        EventApiModule,
        // isExternalFilterPresent / doesExternalFilterPass (page-level filters such as the comparison material select).
        ExternalFilterModule,
        // Infor LN Quick Inline Editing custom cell editors (text, number, popover select, AdasiCalendar date).
        CustomEditorModule,
    ];
    if (import.meta.env && import.meta.env.DEV) modules.push(ValidationModule);
    ModuleRegistry.registerModules(modules);
}

