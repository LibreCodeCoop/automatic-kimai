(() => {
  const form = document.querySelector('form[data-client-catalog]');
  if (!form) return;
  const status = form.querySelector('[data-status]');
  const field = (name) => form.elements.namedItem(name);
  const fill = (name, rows, prompt) => {
    const options = [{ id: '', name: prompt }, ...rows.filter((row) => row.visible !== false)];
    field(name).replaceChildren(...options.map((row) => {
      const option = document.createElement('option');
      option.value = String(row.id);
      option.textContent = row.name || String(row.id);
      return option;
    }));
  };
  fetch(@json(route('kimai.catalog')), {
    credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
  }).then(async (response) => {
    if (!response.ok) throw new Error('unavailable');
    const data = await response.json();
    const projects = () => {
      const customer = Number(field('customer_id').value);
      fill('project_id', data.projects.filter((row) => row.customer_id === customer), 'Escolha um projeto');
      activities();
    };
    const activities = () => {
      const project = Number(field('project_id').value);
      fill('activity_id', project ? data.activities.filter((row) =>
        row.project_id === null || row.project_id === project) : [], 'Escolha uma atividade');
    };
    fill('customer_id', data.customers, 'Escolha um cliente');
    const previous = @json(['customer_id'=>old('customer_id'),'project_id'=>old('project_id'),'activity_id'=>old('activity_id')]);
    const restore = (name) => {
      const value = String(previous[name] || '');
      if ([...field(name).options].some((option) => option.value === value)) field(name).value = value;
    };
    restore('customer_id');
    projects();
    restore('project_id');
    activities();
    restore('activity_id');
    field('customer_id').addEventListener('change', projects);
    field('project_id').addEventListener('change', activities);
    status.textContent = 'Escolha para onde vão as horas desse cliente.';
  }).catch(() => {
    status.textContent = 'Não foi possível carregar os clientes do Kimai. Verifique a conexão e recarregue a página.';
  });
})();
