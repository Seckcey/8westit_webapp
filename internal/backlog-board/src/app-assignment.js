import { apps } from './data/seed.js';

export const ALL_APPS = 'all';
export const appAssignments = [{ id: ALL_APPS, name: 'All Apps' }, ...apps];
export const appName = id => appAssignments.find(app => app.id === id).name;
export const assignedToApp = (item, app) => item.app === ALL_APPS || item.app === app;
export const matchesApp = (item, app) => !app || assignedToApp(item, app) || item.relatedApps.includes(app);
