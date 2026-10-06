'use strict';
const form = document.querySelector('#enrollment-form');
if (form) {
  const boxes = [...form.querySelectorAll('input[name="disciplinas[]"]')];
  const cardOf = box => box.closest('.course-card');
  const storageKey = `matricula:${form.dataset.draft}`;
  const minutes = value => (value === '' || value === undefined ? null : Number(value));
  // Mesma regra do Serviço Acadêmico: mesmo dia e intervalos que se cruzam.
  const clash = (a, b) => {
    if (a === b) return null;
    if (a.dataset.code === b.dataset.code) return 'turma';
    const [startA, endA, startB, endB] = [a.dataset.start, a.dataset.end, b.dataset.start, b.dataset.end].map(minutes);
    if (!a.dataset.day || a.dataset.day !== b.dataset.day || [startA, endA, startB, endB].includes(null)) return null;
    return startA < endB && startB < endA ? 'horario' : null;
  };
  // Duas turmas marcadas que chocam (sessão restaurada, voltar do navegador): fica a primeira.
  const normalize = () => {
    const kept = [];
    boxes.filter(box => box.checked).forEach(box => {
      if (kept.some(other => clash(box, other))) box.checked = false; else kept.push(box);
    });
  };
  const block = selected => {
    boxes.forEach(box => {
      const card = cardOf(box);
      const note = card.querySelector('.conflict-note');
      const other = box.checked ? null : selected.find(chosen => clash(box, chosen));
      const reason = other && (clash(box, other) === 'turma'
        ? `Você já escolheu a turma ${other.dataset.turma} desta disciplina`
        : `Choca com ${other.dataset.name} (${other.dataset.when})`);
      box.disabled = Boolean(other);
      card.classList.toggle('blocked', Boolean(other));
      card.title = reason || '';
      if (note) { note.hidden = !reason; note.textContent = reason || ''; }
    });
  };
  try {
    const saved = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
    if (Array.isArray(saved)) boxes.forEach(box => { box.checked = saved.includes(box.value); });
  } catch (_) { /* The form remains usable if browser storage is unavailable. */ }
  const refresh = () => {
    normalize();
    const selected = boxes.filter(box => box.checked);
    block(selected);
    boxes.forEach(box => cardOf(box).classList.toggle('selected', box.checked));
    document.querySelector('#selected-count').textContent = selected.length;
    document.querySelector('#selected-credits').textContent = selected.reduce((sum, box) => sum + Number(box.dataset.credits), 0);
    document.querySelector('#selection-empty').hidden = selected.length > 0;
    const list = document.querySelector('#selected-courses');
    list.replaceChildren(...selected.map(box => {
      const item = document.createElement('li');
      const text = document.createElement('span');
      const name = document.createElement('strong'); name.textContent = `${box.dataset.name} · ${box.dataset.turma}`;
      const when = document.createElement('small'); when.textContent = box.dataset.when;
      text.append(name, when);
      const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×';
      remove.setAttribute('aria-label', `Remover ${box.dataset.name}`);
      remove.addEventListener('click', () => { box.checked = false; refresh(); });
      item.append(text, remove); return item;
    }));
    document.querySelector('#submit-enrollment').disabled = selected.length === 0;
    try { sessionStorage.setItem(storageKey, JSON.stringify(selected.map(box => box.value))); } catch (_) {}
  };
  boxes.forEach(box => box.addEventListener('change', refresh));
  const normalizeText = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pt-BR');
  // Na grade as turmas não somem: as que não batem com a busca ficam esmaecidas.
  const filter = () => {
    const query = normalizeText(document.querySelector('#course-search').value.trim());
    const area = document.querySelector('#course-area').value;
    const cards = boxes.map(cardOf);
    cards.forEach(card => {
      card.classList.toggle('dimmed', !normalizeText(card.dataset.search).includes(query) || (area !== '' && area !== card.dataset.area));
    });
    document.querySelector('#search-empty').hidden = cards.some(card => !card.classList.contains('dimmed'));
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

// Minhas solicitações: expande a lista de turmas de cada protocolo.
document.querySelectorAll('[data-details-toggle]').forEach(button => {
  const details = document.getElementById(button.getAttribute('aria-controls'));
  if (!details) return;
  button.hidden = false;
  button.addEventListener('click', () => {
    const open = button.getAttribute('aria-expanded') !== 'true';
    button.setAttribute('aria-expanded', String(open));
    button.closest('tr').classList.toggle('expanded', open);
    details.hidden = !open;
    button.querySelector('.details-label').textContent = open ? 'Ocultar turmas' : 'Ver turmas';
  });
});
