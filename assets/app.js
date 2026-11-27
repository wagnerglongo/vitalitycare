// Confirmação antes de ações sensíveis
document.addEventListener('click', function (ev) {
  var alvo = ev.target.closest('[data-confirmar]');
  if (alvo && !window.confirm(alvo.dataset.confirmar)) {
    ev.preventDefault();
  }
});

// Menu "Mais" no celular
var gaveta = document.querySelector('.gaveta');
if (gaveta) {
  document.querySelectorAll('[data-abrir-menu]').forEach(function (b) {
    b.addEventListener('click', function () { gaveta.hidden = false; });
  });
  gaveta.addEventListener('click', function (ev) {
    if (ev.target === gaveta) { gaveta.hidden = true; }
  });
}

// Lançamento de plantão
var formPlantao = document.getElementById('form-plantao');
if (formPlantao) {
  var campoValor = document.getElementById('campo-valor');
  var dica = document.getElementById('dica-valor');
  var botao = document.getElementById('btn-salvar');
  var rotuloBotao = botao.textContent;

  var semAcento = function (t) { return t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(); };
  var numero = function (t) { return parseFloat(String(t).replace(/\./g, '').replace(',', '.')); };
  var brl = function (n) { return n.toFixed(2).replace('.', ','); };

  // Busca de paciente e de colaborador: os cadastros só aparecem quando o nome é digitado (até 6 por vez)
  formPlantao.querySelectorAll('.busca-lista').forEach(function (grupo) {
    var busca = grupo.querySelector('.busca');
    var vazio = grupo.querySelector('.sem-resultado');
    var filtrar = function () {
      var termo = semAcento(busca.value.trim());
      var visiveis = 0;
      grupo.querySelectorAll('label.extra').forEach(function (l) {
        var marcado = l.querySelector('input').checked;
        var bate = termo !== '' && semAcento(l.dataset.nome).indexOf(termo) !== -1 && visiveis < 6;
        if (bate) { visiveis++; }
        l.hidden = !(bate || marcado);
      });
      vazio.hidden = termo === '' || visiveis > 0;
    };
    busca.addEventListener('input', filtrar);
    busca.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); } });
    grupo.addEventListener('change', function (ev) {
      if (ev.target === busca) { return; } // sair do campo de busca não pode esconder a lista antes do toque no resultado
      busca.value = '';
      filtrar();
      var campo = grupo.dataset.campo;
      var escolhido = grupo.querySelector('input[name="' + campo + '"]:checked');
      var caixa = formPlantao.querySelector('.novo-cadastro[data-novo="' + campo + '"]');
      if (caixa) {
        caixa.hidden = !(escolhido && escolhido.value === 'novo');
        if (!caixa.hidden) { caixa.querySelector('input').focus(); }
      }
    });
  });

  // Quantidade x valor unitário = total. O unitário vem do paciente, enquanto a pessoa não digitar outro.
  var campoQtd = document.getElementById('campo-qtd');
  var totalEl = document.getElementById('total-plantao');
  var esperado = function () {
    var pac = formPlantao.querySelector('input[name=paciente_id]:checked');
    return pac && pac.dataset.valor ? parseFloat(pac.dataset.valor) : null;
  };
  var conferir = function () {
    var qtd = Math.max(0, parseInt(campoQtd.value, 10) || 0);
    var unit = numero(campoValor.value) || 0;
    totalEl.textContent = 'R$ ' + (qtd * unit).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var p = esperado();
    if (p !== null && campoValor.value) {
      var igual = Math.abs(unit - p) < 0.005;
      dica.textContent = igual ? 'Valor unitário do cadastro do paciente.' : 'Atenção: diferente do valor do paciente (R$ ' + brl(p) + ').';
      dica.style.color = igual ? '' : '#b45309';
    }
    botao.textContent = !formPlantao.querySelector('input[name=mes]') && qtd > 1 && rotuloBotao === 'Salvar lançamento'
      ? 'Salvar ' + qtd + ' plantões' : rotuloBotao;
  };
  formPlantao.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-qtd]');
    if (!b) { return; }
    campoQtd.value = Math.min(500, Math.max(1, (parseInt(campoQtd.value, 10) || 1) + parseInt(b.dataset.qtd, 10)));
    conferir();
  });
  formPlantao.addEventListener('change', function (ev) {
    if (ev.target.classList.contains('busca')) { return; }
    if (ev.target.name === 'paciente_id') {
      var p = esperado();
      if (p !== null) {
        campoValor.value = brl(p);
        campoValor.dataset.auto = '1';
      }
    }
    conferir();
  });
  campoValor.addEventListener('input', function () {
    campoValor.dataset.auto = '0';
    conferir();
  });
  campoQtd.addEventListener('input', conferir);
  conferir();
}

// Enviar o formulário ao mudar o campo (filtros de mês/situação) e imprimir,
// sem JavaScript inline (permite a política de segurança CSP mais restrita)
document.addEventListener('change', function (ev) {
  if (ev.target.matches('[data-enviar-ao-mudar]') && ev.target.form) {
    ev.target.form.submit();
  }
});
document.addEventListener('click', function (ev) {
  if (ev.target.closest('[data-imprimir]')) {
    window.print();
  }
});

// Procurar na lista (Pacientes, Colaboradores): filtra as linhas da tabela pelo texto, sem acentos
(function () {
  var semAcento = function (t) { return (t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  document.querySelectorAll('[data-filtrar-tabela]').forEach(function (campo) {
    var caixa = campo.closest('.lista-busca');
    var linhas = caixa.querySelectorAll('tbody tr');
    var aviso = caixa.querySelector('.sem-resultado-tabela');
    campo.addEventListener('input', function () {
      var termo = semAcento(campo.value.trim());
      var visiveis = 0;
      linhas.forEach(function (tr) {
        if (tr.querySelector('.vazio')) { return; }
        var ok = !termo || semAcento(tr.textContent).indexOf(termo) !== -1;
        tr.hidden = !ok;
        if (ok) { visiveis++; }
      });
      if (aviso) { aviso.hidden = visiveis > 0 || !termo; }
    });
  });
})();
