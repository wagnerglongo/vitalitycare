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

// Busca de paciente e de colaborador (lançamento de plantão e de convênio)
(function () {
  var semAcento = function (t) { return t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); };
  // Busca de paciente e de colaborador: os cadastros só aparecem quando o nome é digitado (até 6 por vez)
  document.querySelectorAll('.busca-lista').forEach(function (grupo) {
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
      var caixa = grupo.closest('form').querySelector('.novo-cadastro[data-novo="' + campo + '"]');
      if (caixa) {
        caixa.hidden = !(escolhido && escolhido.value === 'novo');
        if (!caixa.hidden) { caixa.querySelector('input').focus(); }
      }
    });
  });

})();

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

// Lançamento de convênio (Bensaude): quantidade + valor total do analítico -> unitário e partes
var formAt = document.getElementById('form-atendimento');
if (formAt) {
  (function () {
    var num = function (t) { return parseFloat(String(t).replace(/\./g, '').replace(',', '.')) || 0; };
    var brl = function (n) { return 'R$ ' + n.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    var partes = parseInt(formAt.dataset.partes, 10) || 1;
    var de = parseInt(formAt.dataset.de, 10) || 1;
    var avaliacao = parseFloat(formAt.dataset.avaliacao) || 0;
    var aula = parseFloat(formAt.dataset.aula) || 0;
    var item = document.getElementById('at-item');
    var qtd = document.getElementById('at-qtd');
    var total = document.getElementById('at-total');
    var dica = document.getElementById('at-dica');
    var cob = document.getElementById('at-cobertura');
    var cobQtd = document.getElementById('at-cobre-qtd');
    var cobDica = document.getElementById('at-cobre-dica');
    var tipo = function () { var t = formAt.querySelector('input[name=tipo]:checked'); return t ? t.value : 'S'; };
    var editado = total.value !== '';
    var calcular = function () {
      var q = Math.max(1, parseInt(qtd.value, 10) || 1);
      var opt = item && item.value ? item.selectedOptions[0] : null;
      var auto = null;
      if (tipo() === 'A' && avaliacao > 0) {
        auto = q * avaliacao;
      } else if (opt) {
        auto = parseFloat(opt.dataset.valor) * (opt.dataset.porSessao === '1' ? q : 1);
      } else if (aula > 0) {
        auto = q * aula;
      }
      if (auto !== null && !editado) {
        total.value = auto.toFixed(2).replace('.', ',');
      }
      var t = num(total.value);
      var unit = Math.round(t / q * 100) / 100;
      var prof = Math.round(t * partes / de * 100) / 100;
      document.getElementById('at-unit').textContent = brl(unit);
      document.getElementById('at-prof').textContent = brl(prof);
      document.getElementById('at-empresa').textContent = brl(Math.round((t - prof) * 100) / 100);
      dica.textContent = tipo() === 'A' && avaliacao > 0
        ? 'Avaliação: ' + q + ' × ' + brl(avaliacao) + '. Pode corrigir se vier diferente.'
        : opt ? (opt.dataset.porSessao === '1' ? q + ' × ' + brl(parseFloat(opt.dataset.valor)) + ' (sessão avulsa).' : 'Pacote: valor cheio, independente das faltas. Pode corrigir se começou no meio do mês.')
        : aula > 0 ? q + ' aula(s) × ' + brl(aula) + '.'
        : 'Valor total (pacote ou analítico); o unitário é calculado.';
      if (cob) {
        cob.hidden = tipo() !== 'S';
        var c = Math.max(1, parseInt(cobQtd.value, 10) || 1);
        if (c < q && t > 0) {
          var vc = Math.round(unit * c * 100) / 100;
          cobDica.textContent = 'Quem cobriu: ' + c + ' × ' + brl(unit) + ' = ' + brl(vc) + '. Profissional do paciente: ' + (q - c) + ' = ' + brl(Math.round((t - vc) * 100) / 100) + '.';
        } else {
          cobDica.textContent = 'As sessões cobertas precisam ser menos que a quantidade total.';
        }
      }
    };
    formAt.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-qtd]');
      if (!b) { return; }
      qtd.value = Math.min(500, Math.max(1, (parseInt(qtd.value, 10) || 1) + parseInt(b.dataset.qtd, 10)));
      calcular();
    });
    formAt.addEventListener('change', function (ev) {
      if (ev.target.name === 'tipo') { editado = false; if (tipo() === 'S' && !aula && !(item && item.value)) { total.value = ''; } }
      if (ev.target === item) { editado = false; }
      calcular();
    });
    total.addEventListener('input', function () { editado = total.value !== ''; calcular(); });
    qtd.addEventListener('input', calcular);
    if (cobQtd) {
      cobQtd.addEventListener('input', function () {
        var marcar = cob.querySelector('input[name=cobertura]');
        if (marcar) { marcar.checked = true; }
        calcular();
      });
      cob.querySelector('select').addEventListener('change', function () { cob.querySelector('input[name=cobertura]').checked = true; });
    }
    calcular();
  })();
}

// Importar TotalPass: profissional para todos e divisão das aulas entre dois profissionais
var formTp = document.getElementById('form-totalpass');
if (formTp) {
  document.getElementById('tp-todos').addEventListener('change', function () {
    var v = this.value;
    formTp.querySelectorAll('.tp-principal').forEach(function (s) { if (v) { s.value = v; } });
  });
  formTp.addEventListener('input', function (ev) {
    if (!ev.target.classList.contains('tp-qtd')) { return; }
    var tr = ev.target.closest('tr');
    var qtds = tr.querySelectorAll('.tp-qtd');
    if (ev.target === qtds[1]) {
      var total = parseInt(tr.dataset.total, 10);
      qtds[0].value = Math.max(0, total - (parseInt(qtds[1].value, 10) || 0));
    }
  });
}

// Pacientes e categorias: esconde campos que não se aplicam
(function () {
  var sel = document.getElementById('paciente-categoria');
  var campo = document.querySelector('.so-plantao');
  if (sel && campo) {
    var ajustar = function () { campo.hidden = sel.selectedOptions[0].dataset.convenio === '1'; };
    sel.addEventListener('change', ajustar);
    ajustar();
  }
  var formCat = document.getElementById('form-categoria');
  if (formCat) {
    var tipo = formCat.querySelector('select[name=tipo]');
    var bloco = formCat.querySelector('.so-convenio');
    var ajustarCat = function () { bloco.hidden = tipo.value !== 'convenio'; };
    tipo.addEventListener('change', ajustarCat);
    ajustarCat();
  }
})();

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
