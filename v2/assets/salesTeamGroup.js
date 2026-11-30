(function () {
    'use strict';

    var teams = window.salesTeamGroups;
    var get = function (id) { return document.getElementById('st-' + id); };
    var modal = $(get('modal'));
    var form = get('form');
    var save = get('save');
    var lead = $(get('lead'));
    var members = $(get('members'));
    var cards = Array.from(get('list').querySelectorAll('[data-team]'));
    var pending = false;
    var opener;

    lead.select2({ placeholder: 'Choose a lead', dropdownParent: modal, width: '100%' });
    members.select2({ placeholder: 'Choose members', dropdownParent: modal, width: '100%' });

    function filter() {
        var search = get('search').value.trim().toLowerCase();
        var visible = 0;
        cards.forEach(function (card) {
            var team = teams[card.dataset.team];
            var searchable = [team.name, team.lead].concat(team.members).join(' ').toLowerCase();
            card.hidden = !searchable.includes(search);
            if (!card.hidden) visible++;
        });
        get('empty').hidden = visible > 0;
        get('count').textContent = visible + (visible === 1 ? ' team' : ' teams');
    }

    function open(action, team, button) {
        var deleting = action === 'delete';
        opener = button;
        get('action').value = action;
        get('id').value = team ? team.id : '';
        get('title').textContent = action === 'create' ? 'Create team' : (deleting ? 'Delete team' : 'Edit team');
        get('fields').hidden = deleting;
        get('fields').querySelectorAll('input, select').forEach(function (field) { field.disabled = deleting; });
        get('name').value = team ? team.name : '';
        lead.val(team ? team.lead : '').trigger('change');
        members.val(team ? team.members : []).trigger('change');
        get('confirm').hidden = !deleting;
        get('confirm').textContent = deleting ? 'Delete “' + team.name + '”? Reports will use the remaining team assignments.' : '';
        get('error').hidden = true;
        save.textContent = deleting ? 'Delete team' : 'Save team';
        save.classList.toggle('btn-danger', deleting);
        save.classList.toggle('btn-primary', !deleting);
        modal.modal('show');
    }

    get('search').addEventListener('input', filter);
    get('create').addEventListener('click', function () { open('create', null, this); });
    get('list').addEventListener('click', function (event) {
        var button = event.target.closest('[data-action]');
        if (button) open(button.dataset.action, teams[button.closest('[data-team]').dataset.team], button);
    });
    modal.on('shown.bs.modal', function () {
        (get('action').value === 'delete' ? form.querySelector('.modal-footer .btn-default') : get('name')).focus();
    });
    modal.on('hide.bs.modal', function (event) { if (pending) event.preventDefault(); });
    modal.on('hidden.bs.modal', function () { if (opener) opener.focus(); });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (pending) return;
        pending = true;
        save.disabled = true;
        get('error').hidden = true;
        var fields = new FormData(form);
        var payload = { FormID: fields.get('FormID'), action: fields.get('action'), id: fields.get('id'),
            name: fields.get('name'), lead: fields.get('lead'), members: fields.getAll('members[]') };
        fetch('salesTeamGroup.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload), credentials: 'same-origin' })
            .then(function (response) {
                if (response.redirected) throw new Error('Your session has expired. Reload the page and try again.');
                return response.json().then(function (result) {
                    if (!response.ok) throw new Error(result.message);
                    window.location.reload();
                });
            }).catch(function (error) {
                get('error').textContent = error instanceof SyntaxError ? 'The team change could not be saved. Try again.' : error.message;
                get('error').hidden = false;
                pending = false;
                save.disabled = false;
            });
    });
    filter();
})();
