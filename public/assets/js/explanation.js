/**
 * Opens a question's rich explanation in a modal. The explanation HTML (rendered and sanitized by the admin) is
 * shown in a sandboxed frame together with explanation.css, which is shared with the mobile apps.
 */
document.addEventListener("DOMContentLoaded", function() {

    const modalElement = document.getElementById('explanationModal');
    if (!modalElement) {
        return;
    }
    const frameElement = modalElement.querySelector('.js-explanation-frame');
    const stylesheetUrl = new URL(modalElement.dataset.stylesheetUrl, window.location.href).href;
    const imagesUrl = new URL(modalElement.dataset.imagesUrl, window.location.href).href;
    let resizeObserver = null;

    document.addEventListener('click', (e) => {
        const button = e.target instanceof Element ? e.target.closest('.js-explanation-button') : null;
        if (!button) {
            return;
        }
        e.preventDefault();
        openExplanation(button);
    });

    frameElement.addEventListener('load', () => {
        const frameDocument = frameElement.contentDocument;
        if (!frameDocument || !frameDocument.body) {
            return;
        }
        // grow the frame with its content, the modal body scrolls instead of the frame
        fitFrameHeight();
        if (resizeObserver) {
            resizeObserver.disconnect();
        }
        resizeObserver = new ResizeObserver(fitFrameHeight);
        resizeObserver.observe(frameDocument.body);
    });

    modalElement.addEventListener('hidden.bs.modal', () => {
        if (resizeObserver) {
            resizeObserver.disconnect();
            resizeObserver = null;
        }
        frameElement.removeAttribute('srcdoc');
        frameElement.style.height = '';
    });

    function openExplanation(button) {
        const questionId = button.dataset.questionId;
        const contentElement = document.querySelector(`.js-explanation-content[data-question-id="${CSS.escape(questionId)}"]`);
        if (!contentElement) {
            return;
        }

        frameElement.srcdoc = buildExplanationDocument(contentElement.innerHTML);
        bootstrap.Modal.getOrCreateInstance(modalElement).show();
    }

    function buildExplanationDocument(explanationHtml) {
        // explanation.css picks colours by class on <html>, follow the colour mode chosen on the web
        const theme = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';

        return '<!DOCTYPE html>'
            + `<html lang="cs" class="${theme}"><head><meta charset="utf-8">`
            + '<meta name="viewport" content="width=device-width, initial-scale=1">'
            // image names in the HTML are bare file names, links open outside the explanation
            + `<base href="${imagesUrl}" target="_blank">`
            + `<link rel="stylesheet" href="${stylesheetUrl}">`
            // the modal provides background and padding; flow-root keeps margins of the content inside body,
            // so body height is the whole content height
            + '<style>body { background: transparent; padding: 0; display: flow-root; }</style>'
            + `</head><body>${explanationHtml}</body></html>`;
    }

    function fitFrameHeight() {
        const frameDocument = frameElement.contentDocument;
        if (frameDocument && frameDocument.body) {
            // measure the content, not the document: document is never shorter than the frame itself,
            // so the frame could only grow (e.g. after being laid out narrow while the modal was still hidden)
            frameElement.style.height = Math.ceil(frameDocument.body.getBoundingClientRect().height) + 'px';
        }
    }

});
