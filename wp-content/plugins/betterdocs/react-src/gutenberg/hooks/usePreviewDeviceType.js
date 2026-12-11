import { useEffect } from '@wordpress/element';
import { select } from '@wordpress/data';
import getPreviewDeviceType from '../util/helpers/getPreviewDeviceType';

const usePreviewDeviceType = (setAttributes, attributeName = 'resOption', dependencies = []) => {
    useEffect(() => {
        const editorType = window?.betterDocsBlocksHelper?.editorType ?? 'core/edit-post';
        setAttributes({
            [attributeName]: getPreviewDeviceType( editorType, select ),
        });
    }, dependencies);
}

export default usePreviewDeviceType
