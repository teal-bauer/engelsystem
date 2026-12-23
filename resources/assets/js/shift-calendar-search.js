import { ready } from './ready';

ready(() => {
  const shiftCalendarSearch = document.getElementById('shiftCalendarSearch');
  const shiftCalendarSearchContainer = document.getElementById('shiftCalendarSearchContainer');
  const shiftCalendarSearchClear = document.getElementById('shiftCalendarSearchClear');

  if (!shiftCalendarSearch || !shiftCalendarSearchContainer || !shiftCalendarSearchClear) {
    return;
  }

  shiftCalendarSearchContainer.classList.remove('d-none');
  shiftCalendarSearch.addEventListener('input', () => filterShifts(shiftCalendarSearch.value));

  shiftCalendarSearchClear.addEventListener('click', (evt) => {
    evt.preventDefault();
    shiftCalendarSearch.value = '';
    filterShifts('');
  });

  if (shiftCalendarSearch.value !== '') {
    filterShifts(shiftCalendarSearch.value);
  }
});

function filterShifts(text) {
  for (const row of document.querySelectorAll('.shift-table tbody tr')) {
    row.classList.toggle('d-none', !row.textContent.toLowerCase().includes(text.toLowerCase()));
  }

  const allLanes = document.querySelectorAll('.shift-calendar .lane:not(.time):not(.date)');
  for (const lane of allLanes) {
    let hasSearchedShift = false;
    const allShifts = lane.querySelectorAll('.shift-card > .card');
    for (const shift of allShifts) {
      const containsText = shift.textContent.toLowerCase().includes(text.toLowerCase());
      shift.style.opacity = containsText ? '' : '0.1';
      if (containsText) {
        hasSearchedShift = true;
      }
    }
    lane.style.display = hasSearchedShift ? '' : 'none';
  }
}
