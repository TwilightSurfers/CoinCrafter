$(document).ready(function() {
    let selectedRow = null;
    let selectedId = null;
    let dataTable = null;
    
    // Initialize Tabulator
    function initializeDataTable() {
        if (dataTable) {
            dataTable.destroy();
            dataTable = null;
        }
        
        if (typeof hasData !== 'undefined' && hasData && typeof tableHeaders !== 'undefined' && tableHeaders.length > 0) {
            try {
                // Generate columns dynamically from PHP headers
                const columns = tableHeaders.map(header => ({
                    title: header,
                    field: header,
                    headerFilter: "input",
                    headerFilterPlaceholder: "Filter " + header + "...",
                    resizable: true,
                    formatter: header === 'form_options' ? function(cell) {
                        const value = cell.getValue();
                        if (value === null || value === undefined) {
                            return '<span class="text-muted">NULL</span>';
                        }
                        // Use the placeholder (e.g., "Basic ERC20 Form") with tooltip for full content
                        const stringValue = String(value);
                        const fullContent = tableData.find(row => row.id === cell.getRow().getData().id)?.original_form_options || stringValue;
                        return '<span title="' + fullContent.substring(0, 200).replace(/"/g, '&quot;') + '...' + '">' + stringValue + '</span>';
                    } : function(cell) {
                        const value = cell.getValue();
                        if (value === null || value === undefined) {
                            return '<span class="text-muted">NULL</span>';
                        }
                        const stringValue = String(value);
                        if (stringValue.length > 100) {
                            return '<span title="' + stringValue.replace(/"/g, '&quot;') + '">' + 
                                   stringValue.substring(0, 100) + '...</span>';
                        }
                        return stringValue;
                    }
                }));

                // Initialize Tabulator
                dataTable = new Tabulator("#dataTable", {
                    height: "560px",
                    data: tableData,
                    layout: "fitColumns",
                    responsiveLayout: "collapse",
                    pagination: "local",
                    paginationSize: 32,
                    paginationSizeSelector: [16, 32, 64, 128],
                    movableColumns: true,
                    renderVertical: "virtual",
                    resizableRows: true,
                    autoResize: true,
                    selectable: 1,
                    selectableRollingSelection: false,
                    columns: columns,
                    initialSort: [
                        {column: tableHeaders[0], dir: "asc"}
                    ],
                    rowHeight: 35,
                    headerHeight: 40,
                    langs: {
                        "default": {
                            "pagination": {
                                "page_size": "Show",
                                "page_title": "Show Page",
                                "first": "First",
                                "first_title": "First Page",
                                "last": "Last",
                                "last_title": "Last Page",
                                "prev": "Prev",
                                "prev_title": "Prev Page",
                                "next": "Next",
                                "next_title": "Next Page",
                                "all": "All",
                                "counter": {
                                    "showing": "Showing",
                                    "of": "of",
                                    "rows": "rows",
                                    "pages": "pages"
                                }
                            }
                        }
                    }
                });

                // Row selection event
                dataTable.on("rowClick", function(e, row) {
                    handleRowSelection(row);
                });

                dataTable.on("rowSelectionChanged", function(data, rows) {
                    if (rows.length > 0) {
                        handleRowSelection(rows[0]);
                    } else {
                        clearRowSelection();
                    }
                });

                console.log('Tabulator initialized successfully with', tableData.length, 'rows');
                
            } catch (error) {
                console.error('Tabulator initialization failed:', error);
                showNoDataMessage();
            }
        } else {
            console.log('Skipping Tabulator initialization - no data available');
            showNoDataMessage();
        }
    }

    // Handle row selection
    function handleRowSelection(row) {
        if (selectedRow && selectedRow !== row) {
            selectedRow.deselect();
        }
        
        selectedRow = row;
        selectedId = row.getData().id;
        
        row.select();
        
        $('#editBtn, #deleteBtn').prop('disabled', false).addClass('show');
        
        console.log('Selected row with ID:', selectedId);
    }

    // Clear row selection
    function clearRowSelection() {
        if (selectedRow) {
            selectedRow.deselect();
        }
        selectedRow = null;
        selectedId = null;
        $('#editBtn, #deleteBtn').prop('disabled', true).removeClass('show');
    }

    // Show no data message
    function showNoDataMessage() {
        $('#dataTable').html(`
            <div class="alert alert-info text-center py-5">
                <i class="fas fa-database fa-3x mb-3 text-muted"></i>
                <h5>No Data Available</h5>
                <p class="text-muted mb-0">This table contains no records. Use the "Add New Record" button to create the first entry.</p>
            </div>
        `);
    }
    
    // Initialize on page load
    initializeDataTable();

    // Table selection change
    $('#tableSelect').change(function() {
        const selectedTable = $(this).val();
        window.location.href = 'database-management.php?table=' + selectedTable;
    });

    // Edit button click
    $('#editBtn').click(function() {
        if (!selectedId) {
            alert('Please select a record to edit.');
            return;
        }
        
        const table = $('#tableSelect').val();
        $('#editId').val(selectedId);

        $('#editModalBody').html('<div class="text-center py-4"><div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div></div>');
        $('#editModal').modal('show');

        $.ajax({
            url: 'get-record.php',
            method: 'GET',
            data: { table: table, id: selectedId },
            dataType: 'json',
            success: function(data) {
                let html = '<div class="row">';
                for (let key in data) {
                    if (key !== 'id' && key.indexOf('created_at') === -1 && key.indexOf('updated_at') === -1) {
                        const isTextArea = (typeof data[key] === 'string' && data[key].length > 100) || 
                                          key.includes('json') || key.includes('text') || key.includes('description') ||
                                          key.includes('context') || key.includes('details') || key.includes('form_options') ||
                                          key.includes('training_guide');
                        
                        const value = data[key] || '';
                        
                        html += `
                            <div class="col-md-6 mb-3">
                                <label for="edit_${key}" class="form-label">
                                    <i class="fas fa-${getFieldIcon(key)}"></i> ${key}
                                </label>
                                ${isTextArea ? 
                                    `<textarea class="form-control" name="fields[${key}]" id="edit_${key}" rows="4" style="font-family: 'Courier New', monospace; font-size: 0.85rem;">${value}</textarea>` :
                                    `<input type="${getInputType(key)}" class="form-control" name="fields[${key}]" id="edit_${key}" value="${value}">`
                                }
                                <small class="form-text text-muted">${getFieldHint(key)}</small>
                            </div>
                        `;
                    }
                }
                html += '</div>';
                $('#editModalBody').html(html);
            },
            error: function(xhr, status, error) {
                console.error('AJAX Error:', xhr, status, error);
                $('#editModalBody').html('<div class="alert alert-danger">Error loading record: ' + error + '</div>');
            }
        });
    });

    // Delete button click
    $('#deleteBtn').click(function() {
        if (!selectedId) {
            alert('Please select a record to delete.');
            return;
        }
        
        $('#deleteId').val(selectedId);
        
        if (selectedRow) {
            const rowData = selectedRow.getData();
            const displayData = [];
            
            let count = 0;
            for (let key in rowData) {
                if (key !== 'id' && count < 3) {
                    displayData.push(String(rowData[key] || '').substring(0, 50));
                    count++;
                }
            }
            
            $('#deleteRecordInfo').html('<strong>Record ID:</strong> ' + selectedId + '<br><small class="text-muted">First few fields: ' + displayData.join(', ') + '...</small>');
        }
        
        $('#deleteModal').modal('show');
    });

    // Form validation
    $('#editForm, #insertForm').on('submit', function(e) {
        const form = $(this);
        const requiredFields = form.find('[required]');
        let valid = true;
        
        requiredFields.each(function() {
            if (!$(this).val().trim()) {
                $(this).addClass('is-invalid');
                valid = false;
            } else {
                $(this).removeClass('is-invalid');
            }
        });
        
        if (!valid) {
            e.preventDefault();
            alert('Please fill in all required fields.');
        }
    });

    // Clear form validation on input
    $(document).on('input change', '.form-control', function() {
        $(this).removeClass('is-invalid');
    });
    
    // Helper functions for better field display
    function getFieldIcon(fieldName) {
        const iconMap = {
            'name': 'tag',
            'email': 'envelope',
            'password': 'lock',
            'url': 'link',
            'wallet': 'wallet',
            'address': 'map-marker-alt',
            'amount': 'dollar-sign',
            'hash': 'hashtag',
            'key': 'key',
            'value': 'database',
            'id': 'fingerprint',
            'code': 'code',
            'data': 'file-code'
        };
        
        for (let key in iconMap) {
            if (fieldName.toLowerCase().includes(key)) {
                return iconMap[key];
            }
        }
        return 'edit';
    }
    
    function getInputType(fieldName) {
        if (fieldName.includes('email')) return 'email';
        if (fieldName.includes('password')) return 'password';
        if (fieldName.includes('url')) return 'url';
        if (fieldName.includes('date')) return 'date';
        return 'text';
    }
    
    function getFieldHint(fieldName) {
        const hintMap = {
            'email': 'Valid email address required',
            'password': 'Leave empty to keep current password',
            'url': 'Include http:// or https://',
            'wallet': 'Valid blockchain wallet address',
            'json': 'Valid JSON format required',
            'hash': 'Transaction or contract hash',
            'key': 'Unique identifier'
        };
        
        for (let key in hintMap) {
            if (fieldName.toLowerCase().includes(key)) {
                return hintMap[key];
            }
        }
        return '';
    }
});