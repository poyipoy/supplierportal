/**
 * First module of a page with a list (`<x-ui.ag-grid>`): asks for the rows before `app.js` starts, so the
 * server is already working on them while the grid is being built. Without it the grid asks for them itself.
 */
import { askForFirstWindows } from './adasi-ag-first-window.js';

askForFirstWindows(document);
