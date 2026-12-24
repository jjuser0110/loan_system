<!-- Vendor -->
<script src="{{ asset('porto-assets/vendor/jquery/jquery.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jquery-browser-mobile/jquery.browser.mobile.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/popper/umd/popper.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/bootstrap-datepicker/js/bootstrap-datepicker.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/common/common.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/nanoscroller/nanoscroller.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/magnific-popup/jquery.magnific-popup.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jquery-placeholder/jquery.placeholder.js') }}"></script>

<!-- Specific Page Vendor -->
<script src="{{ asset('porto-assets/vendor/jquery-ui/jquery-ui.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqueryui-touch-punch/jquery.ui.touch-punch.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jquery-appear/jquery.appear.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/bootstrap-multiselect/js/bootstrap-multiselect.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jquery.easy-pie-chart/jquery.easypiechart.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/flot/jquery.flot.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/flot.tooltip/jquery.flot.tooltip.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/flot/jquery.flot.pie.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/flot/jquery.flot.categories.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/flot/jquery.flot.resize.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jquery-sparkline/jquery.sparkline.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/raphael/raphael.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/morris/morris.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/gauge/gauge.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/snap.svg/snap.svg.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/liquid-meter/liquid.meter.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/jquery.vmap.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/data/jquery.vmap.sampledata.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/maps/jquery.vmap.world.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/maps/continents/jquery.vmap.africa.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/maps/continents/jquery.vmap.asia.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/maps/continents/jquery.vmap.australia.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/maps/continents/jquery.vmap.europe.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/maps/continents/jquery.vmap.north-america.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/jqvmap/maps/continents/jquery.vmap.south-america.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/select2/js/select2.js') }}"></script>
<script src="{{ asset('js/sweetalert2.min.js') }}"></script>

<!-- Theme Base, Components and Settings -->
<script src="{{ asset('porto-assets/js/theme.js') }}"></script>

<!-- Theme Custom -->
<script src="{{ asset('porto-assets/js/custom.js') }}"></script>

<!-- Theme Initialization Files -->
<script src="{{ asset('porto-assets/js/theme.init.js') }}"></script>

<!-- Examples -->
<script src="{{ asset('porto-assets/js/examples/examples.dashboard.js') }}"></script>

<script src="{{ asset('porto-assets/vendor/select2/js/select2.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/media/js/jquery.dataTables.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/media/js/dataTables.bootstrap5.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/extras/TableTools/Buttons-1.4.2/js/dataTables.buttons.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/extras/TableTools/Buttons-1.4.2/js/buttons.bootstrap4.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/extras/TableTools/Buttons-1.4.2/js/buttons.html5.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/extras/TableTools/Buttons-1.4.2/js/buttons.print.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/extras/TableTools/JSZip-2.5.0/jszip.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/extras/TableTools/pdfmake-0.1.32/pdfmake.min.js') }}"></script>
<script src="{{ asset('porto-assets/vendor/datatables/extras/TableTools/pdfmake-0.1.32/vfs_fonts.js') }}"></script>
<script src="{{ asset('porto-assets/js/examples/examples.datatables.default.js') }}"></script>
<script src="{{ asset('porto-assets/js/examples/examples.datatables.row.with.details.js') }}"></script>
<script src="{{ asset('porto-assets/js/examples/examples.datatables.tabletools.js') }}"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
<script>
    // Chinese text in PDFs: loads a Chinese font (Noto Sans SC) and uses it instead of Helvetica.
    (function () {
        const FONT = 'NotoSansSC';
        let fontData = null;

        function toBase64(buf) {
            const bytes = new Uint8Array(buf);
            let s = '';
            for (let i = 0; i < bytes.length; i += 0x8000) {
                s += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
            }
            return btoa(s);
        }

        // Start loading the font in the background (pages with a PDF button call this)
        window.pdfPreloadChinese = function () {
            if (!window._pdfFontPromise) {
                window._pdfFontPromise = Promise.all([
                    fetch("{{ asset('fonts/NotoSansSC-Regular.ttf') }}").then(r => r.arrayBuffer()),
                    fetch("{{ asset('fonts/NotoSansSC-Bold.ttf') }}").then(r => r.arrayBuffer())
                ]).then(([regular, bold]) => {
                    fontData = { regular: toBase64(regular), bold: toBase64(bold) };
                }).catch(() => {});
            }
            return window._pdfFontPromise;
        };

        // Call right after "new jsPDF(...)": Helvetica text is drawn with the Chinese font
        window.pdfUseChinese = function (doc) {
            if (!fontData) return false;
            doc.addFileToVFS('NotoSansSC-Regular.ttf', fontData.regular);
            doc.addFont('NotoSansSC-Regular.ttf', FONT, 'normal');
            doc.addFileToVFS('NotoSansSC-Bold.ttf', fontData.bold);
            doc.addFont('NotoSansSC-Bold.ttf', FONT, 'bold');
            const originalSetFont = doc.setFont.bind(doc);
            doc.setFont = function (name, style, weight) {
                if (!name || /^(helvetica|times|courier)$/i.test(name)) {
                    name = FONT;
                    style = /bold/i.test(style || '') ? 'bold' : 'normal';
                }
                return originalSetFont(name, style, weight);
            };
            doc.setFont(FONT, 'normal');
            return true;
        };
    })();
</script>

@yield('scripts')
<script>
    function showLoading(){
        var overlay = document.getElementById('overlay');
        overlay.style.display = 'flex';
    }

    function hideLoading(){
        var overlay = document.getElementById('overlay');
        overlay.style.display = 'none';
    }

    function formatDate(dateString){
        const date = new Date(dateString);
        return date.getFullYear() + '-' +
           ('0' + (date.getMonth() + 1)).slice(-2) + '-' +
           ('0' + date.getDate()).slice(-2) + ' ' +
           ('0' + date.getHours()).slice(-2) + ':' +
           ('0' + date.getMinutes()).slice(-2);
    }

    function formatCredit(x) {
        return parseFloat(x).toFixed(2);
    }

    function setDefaultSwal(icon, title, text){
        Swal.fire({
            icon: icon,
            title: title,
            text: text,
            customClass: {
                htmlContainer: 'cus-swal-html',
                confirmButton: 'cus-swal-confirm',
            }
        })
    }

    function setReloadSwal(icon, title, text){
        Swal.fire({
            icon: icon,
            title: title,
            text: text,
            customClass: {
                htmlContainer: 'cus-swal-html',
                confirmButton: 'cus-swal-confirm',
            }
        }).then(function() {
            location.reload();
        });
    }

    function setRedirectSwal(icon, title, text, link){
        Swal.fire({
            icon: icon,
            title: title,
            text:text,
            showCancelButton: false,
            confirmButtonText: 'OK'
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = link;
            }
        });
    }

    function setConfirmationSwal(title, text, confirmText = "Yes", cancelText = "No") {
        return Swal.fire({
            title: title,
            text: text,
            icon: "warning",
            showCancelButton: true,
            confirmButtonText: confirmText,
            cancelButtonText: cancelText,
            customClass: {
                htmlContainer: 'cus-swal-html',
                confirmButton: 'cus-swal-confirm',
                cancelButton: 'cus-swal-cancel',
            }
        });
    }
</script>

<script>
function showLoading() {
    const loadingOverlay = document.getElementById('loadingOverlay');
    loadingOverlay.style.display = 'flex';
    return true;
}

function hideLoading() {
    const loadingOverlay = document.getElementById('loadingOverlay');
    loadingOverlay.style.display = 'none';
}

function submitReferenceForm() {
    const form = document.getElementById('referenceForm');
    
    // Validate first
    if (!form.checkValidity()) {
        form.reportValidity();
        return false;
    }
    
    // Close modal first
    $.magnificPopup.close();
    
    // Short delay to ensure modal is closed, then show loading and submit
    setTimeout(function() {
        showLoading();
        form.submit();
    }, 100);
}

function submitReferenceEditForm() {
    const form = document.getElementById('referenceEditForm');
    
    // Validate first
    if (!form.checkValidity()) {
        form.reportValidity();
        return false;
    }
    
    // Close modal first
    $.magnificPopup.close();
    
    // Short delay to ensure modal is closed, then show loading and submit
    setTimeout(function() {
        showLoading();
        form.submit();
    }, 100);
}

function submitAssetForm() {
    const form = document.getElementById('assetForm');
    
    // Validate first
    if (!form.checkValidity()) {
        form.reportValidity();
        return false;
    }
    
    // Close modal first
    $.magnificPopup.close();
    
    // Short delay to ensure modal is closed, then show loading and submit
    setTimeout(function() {
        showLoading();
        form.submit();
    }, 100);
}

function submitAssetEditForm() {
    const form = document.getElementById('assetEditForm');
    
    // Validate first
    if (!form.checkValidity()) {
        form.reportValidity();
        return false;
    }
    
    // Close modal first
    $.magnificPopup.close();
    
    // Short delay to ensure modal is closed, then show loading and submit
    setTimeout(function() {
        showLoading();
        form.submit();
    }, 100);
}

document.addEventListener('DOMContentLoaded', function () {
    
    @if($errors->any())
        hideLoading();
    @endif

    window.addEventListener('pageshow', function(event) {
        hideLoading();
    });

    document.querySelectorAll('.modal').forEach(function(modal) {
        modal.addEventListener('hidden.bs.modal', function() {
            hideLoading();
        });
    });

});

function reloadAfterLang(e) {
    e.preventDefault();

    const url = e.currentTarget.href;

    fetch(url)
        .then(() => {
            location.reload(); // 🔥 reload page after language set
        });
}
</script>