'use strict';
const form = document.querySelector('#enrollment-form');
if (form) {
  const boxes = [...form.querySelectorAll('input[name="disciplinas[]"]')];
  const cards = [...form.querySelectorAll('.course-card')];
  const storageKey = `matricula:${form.dataset.draft}`;
  try {
    const saved = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
    if (Array.isArray(saved)) boxes.forEach(box => { box.checked = saved.includes(box.value); });
  } catch (_) { /* The form remains usable if browser storage is unavailable. */ }
  const refresh = () => {
    const selected = boxes.filter(box => box.checked);
    boxes.forEach(box => box.closest('.course-card').classList.toggle('selected', box.checked));
    document.querySelector('#selected-count').textContent = selected.length;
    document.querySelector('#selected-credits').textContent = selected.reduce((sum, box) => sum + Number(box.dataset.credits), 0);
    document.querySelector('#selection-empty').hidden = selected.length > 0;
    const list = document.querySelector('#selected-courses');
    list.replaceChildren(...selected.map(box => {
      const item = document.createElement('li');
      const name = document.createElement('span'); name.textContent = box.dataset.name;
      const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×';
      remove.setAttribute('aria-label', `Remover ${box.dataset.name}`);
      remove.addEventListener('click', () => { box.checked = false; refresh(); });
      item.append(name, remove); return item;
    }));
    document.querySelector('#submit-enrollment').disabled = selected.length === 0;
    try { sessionStorage.setItem(storageKey, JSON.stringify(selected.map(box => box.value))); } catch (_) {}
  };
  boxes.forEach(box => box.addEventListener('change', refresh));
  const normalize = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pt-BR');
  const filter = () => {
    const query = normalize(document.querySelector('#course-search').value.trim());
    const area = document.querySelector('#course-area').value;
    cards.forEach(card => { card.hidden = !normalize(card.dataset.search).includes(query) || (area !== '' && area !== card.dataset.area); });
    document.querySelector('#search-empty').hidden = cards.some(card => !card.hidden);
  };
  document.querySelector('#course-search').addEventListener('input', filter);
  document.querySelector('#course-area').addEventListener('change', filter);
  form.addEventListener('submit', event => {
    if (!boxes.some(box => box.checked)) { event.preventDefault(); return; }
    const button = document.querySelector('#submit-enrollment');
    button.disabled = true; button.textContent = 'Confirmando envio…';
  });
  window.addEventListener('pageshow', refresh);
  refresh();
}
