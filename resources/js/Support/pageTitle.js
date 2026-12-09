// Titles a page has written in full (a lodge's public pages end with the lodge's own name, never the app's).
const complete = new Set();

export const completeTitle = (title) => {
    complete.add(title);
    return title;
};

export const appTitle = (appName) => (title) => (!title ? appName : complete.has(title) ? title : `${title} - ${appName}`);
