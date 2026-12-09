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
    RenderApiModule, RowApiModule, ValidationModule,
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
    ];
    if (import.meta.env && import.meta.env.DEV) modules.push(ValidationModule);
    ModuleRegistry.registerModules(modules);
}

