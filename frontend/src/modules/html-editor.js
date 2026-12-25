import {
    Autoformat, BlockQuote, Bold, ClassicEditor, Essentials, Heading, Image, ImageCaption, ImageStyle,
    ImageToolbar, Indent, Italic, Link, List, MediaEmbed, Paragraph, PasteFromOffice, Table, TableToolbar,
    TextTransformation
} from 'ckeditor5';
import 'ckeditor5/ckeditor5.css';

/**
 * Replace a textarea with a rich text editor.
 *
 * The toolbar only offers basic formatting, but the editor drops the markup it has no plugin for: headings,
 * tables, images and so on are needed to preserve the texts that already contain them.
 */
export default async function createEditor(element) {
    const editor = await ClassicEditor.create(element, {
        // CAPS is distributed under the AGPL: use CKEditor under the terms of the GPL.
        licenseKey: 'GPL',
        plugins: [
            Autoformat, BlockQuote, Bold, Essentials, Heading, Image, ImageCaption, ImageStyle, ImageToolbar,
            Indent, Italic, Link, List, MediaEmbed, Paragraph, PasteFromOffice, Table, TableToolbar,
            TextTransformation
        ],
        toolbar: [ 'undo', 'redo', '|', 'bold', 'italic', 'link', 'bulletedList', 'numberedList' ],
        image: { toolbar: [ 'imageStyle:inline', 'imageStyle:block', 'imageStyle:side', '|',
            'toggleImageCaption', 'imageTextAlternative' ] },
        table: { contentToolbar: [ 'tableColumn', 'tableRow', 'mergeTableCells' ] }
    });

    // Called when the form is submitted: do not store the internal ids that the editor adds to list items.
    const updateSourceElement = editor.updateSourceElement.bind(editor);
    editor.updateSourceElement = (data = editor.getData({ skipListItemIds: true })) => updateSourceElement(data);

    return editor;
}
