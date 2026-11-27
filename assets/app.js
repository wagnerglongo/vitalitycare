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

  // Valor: padrão do paciente para o turno escolhido (cadastrado no paciente), enquanto a pessoa não digitar outro
  var chaveTurno = { D: 'valorD', N: 'valorN', MD: 'valorMd', MN: 'valorMn' };
  var esperado = function () {
    var pac = formPlantao.querySelector('input[name=paciente_id]:checked');
    var turno = formPlantao.querySelector('input[name=turno]:checked');
    var chave = chaveTurno[turno ? turno.value : 'D'] || 'valorD';
    if (!pac || !pac.dataset[chave]) { return null; }
    // duração diferente da normal: valor proporcional às horas
    var horas = formPlantao.querySelector('input[name=horas]:checked');
    var h = horas && horas.value ? parseFloat(horas.value) : 0;
    var normal = turno ? parseFloat(turno.dataset.horas || '12') : 12; // 12h, ou 6h no meio plantão
    return parseFloat(pac.dataset[chave]) * (h ? h / normal : 1);
  };
  var conferir = function () {
    var p = esperado();
    if (p !== null && campoValor.value) {
      var igual = Math.abs(numero(campoValor.value) - p) < 0.005;
      dica.textContent = igual ? 'Valor padrão deste paciente para o turno escolhido.' : 'Atenção: diferente do valor padrão (R$ ' + brl(p) + ').';
      dica.style.color = igual ? '' : '#b45309';
    }
    var dias = formPlantao.querySelectorAll('input[name="datas[]"]:checked').length;
    var extra = formPlantao.querySelector('input[name=data_extra]');
    if (extra && extra.value) { dias++; }
    if (formPlantao.querySelector('input[name="datas[]"]')) {
      botao.textContent = dias > 1 ? 'Salvar ' + dias + ' plantões' : rotuloBotao;
    }
  };
  formPlantao.addEventListener('change', function (ev) {
    if (ev.target.classList.contains('busca')) { return; }
    if (ev.target.name === 'paciente_id' || ev.target.name === 'turno' || ev.target.name === 'horas') {
      var p = esperado();
      if (p !== null && (campoValor.dataset.auto === '1' || !campoValor.value || ev.target.name === 'paciente_id' || ev.target.name === 'horas')) {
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
