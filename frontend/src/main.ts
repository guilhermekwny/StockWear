import { bootstrapApplication } from '@angular/platform-browser';
import { provideRouter, RouterOutlet, Routes } from '@angular/router';
import { Component, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { HttpClientModule } from '@angular/common/http';
import { FormsModule } from '@angular/forms';

const routes: Routes = [];

@Component({
  selector: 'app-root',
  standalone: true,
  imports: [CommonModule, RouterOutlet, HttpClientModule, FormsModule],
  template: `
  <div class="layout">
    <header>
      <h1>StockWear SaaS</h1>
      <p>Gestão de estoque por caixas para lojas e brechós</p>
    </header>

    <section class="grid">
      <article class="card" *ngFor="let metric of metrics">
        <h3>{{ metric.label }}</h3>
        <strong>{{ metric.value }}</strong>
      </article>
    </section>

    <section class="card">
      <h2>Fluxo operacional</h2>
      <ol>
        <li>Cadastre caixas com identificação única.</li>
        <li>Inclua itens por cliente com código sequencial automático.</li>
        <li>Use filtros por nome, telefone, código, status e data.</li>
        <li>Informe cliente por WhatsApp e acompanhe retirada.</li>
      </ol>
    </section>
  </div>
  `
})
class AppComponent {
  protected readonly metrics = [
    { label: 'Total de caixas', value: 0 },
    { label: 'Itens em estoque', value: 0 },
    { label: 'Clientes informados', value: 0 },
    { label: 'Aguardando retirada', value: 0 },
    { label: 'Itens retirados', value: 0 },
  ];
}

bootstrapApplication(AppComponent, {
  providers: [provideRouter(routes)]
});
