// D179: criar a própria senha depois de entrar com a provisória.
import { $ } from '../shared/dom.js';
import { api } from '../shared/api.js';
import { icone } from '../shared/icones.js';

const form = $('#form-nova-senha');
const botao = form.querySelector('button[type="submit"]');
const geral = $('#erro-geral');

function mostrarErros(erros) {
  for (const nome of ['senha', 'confirmacao']) {
    const el = $(`#erro-${nome}`);
    el.hidden = !erros[nome];
    el.textContent = erros[nome] ?? '';
    form[nome].setAttribute('aria-invalid', erros[nome] ? 'true' : 'false');
  }
  const primeiro = ['senha', 'confirmacao'].find((nome) => erros[nome]);
  if (primeiro) form[primeiro].focus();
}

for (const olho of form.querySelectorAll('[data-mostrar-senha]')) {
  olho.addEventListener('click', () => {
    const entrada = $(`#${olho.dataset.mostrarSenha}`);
    const mostrar = entrada.type === 'password';
    entrada.type = mostrar ? 'text' : 'password';
    olho.setAttribute('aria-pressed', String(mostrar));
    olho.setAttribute('aria-label', mostrar ? 'Esconder a senha' : 'Mostrar a senha');
    olho.innerHTML = icone(mostrar ? 'olho-fechado' : 'olho', 18);
    entrada.focus();
  });
}

form.querySelector('[data-sair]').addEventListener('click', async () => {
  try {
    const r = await api('/api/admin/logout', { metodo: 'POST' });
    location.assign(r.ir_para);
  } catch {
    location.assign('/painel/login');
  }
});

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  geral.hidden = true;
  const senha = form.senha.value;
  const confirmacao = form.confirmacao.value;
  const erros = {};
  if (senha.length < 8) erros.senha = 'A senha precisa de pelo menos 8 caracteres.';
  else if (senha !== confirmacao) erros.confirmacao = 'As duas senhas não são iguais.';
  mostrarErros(erros);
  if (Object.keys(erros).length) return;
  botao.setAttribute('aria-busy', 'true');
  try {
    const r = await api('/api/admin/minha-senha', { metodo: 'POST', corpo: { senha, confirmacao } });
    location.assign(r.ir_para);
  } catch (falha) {
    botao.removeAttribute('aria-busy');
    if (falha.codigo === 'validacao') {
      mostrarErros(falha.campos);
    } else {
      geral.textContent = falha.message;
      geral.hidden = false;
    }
  }
});
