import { bootstrapApplication } from '@angular/platform-browser';
import { provideRouter, RouterOutlet, Routes } from '@angular/router';
import { Component } from '@angular/core';
import { CommonModule } from '@angular/common';
import { HttpClient, HttpClientModule } from '@angular/common/http';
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

    <section class="card cols">
      <div>
        <h2>Configurações da loja</h2>
        <label>Janela de retirada</label>
        <input [(ngModel)]="settings.pickup_time_window" placeholder="18:30 às 21:00" />

        <label>Mensagem WhatsApp</label>
        <textarea [(ngModel)]="settings.whatsapp_message_template" rows="4"></textarea>
        <button (click)="saveSettings()">Salvar configurações</button>
      </div>

      <div>
        <h2>Relatórios</h2>
        <p>Exporte rapidamente os itens do estoque:</p>
        <div class="actions">
          <a [href]="api + '/reports/items?format=excel'" target="_blank">Exportar Excel</a>
          <a [href]="api + '/reports/items?format=pdf'" target="_blank">Exportar PDF</a>
        </div>

        <h2>QR / etiqueta</h2>
        <p>Token lido da câmera:</p>
        <code>{{ qrToken || 'Nenhum token lido' }}</code>
        <button (click)="startCameraReader()">Ler QR pela câmera</button>
      </div>
    </section>
  </div>
  `
})
class AppComponent {
  protected readonly api = 'http://localhost:8000/api';
  protected readonly metrics = [
    { label: 'Total de caixas', value: 0 },
    { label: 'Itens em estoque', value: 0 },
    { label: 'Clientes informados', value: 0 },
    { label: 'Aguardando retirada', value: 0 },
    { label: 'Itens retirados', value: 0 },
  ];

  protected settings = {
    pickup_time_window: '18:30 às 21:00',
    whatsapp_message_template: '{nome_cliente}, seu pedido está pronto, agende sua retirada, somente após {janela_retirada}.',
  };
  protected qrToken = '';

  constructor(private readonly http: HttpClient) {}

  protected saveSettings(): void {
    alert('Conecte o token JWT e endpoint /api/settings para persistir em produção.');
  }

  protected async startCameraReader(): Promise<void> {
    if (!(window as any).BarcodeDetector) {
      alert('BarcodeDetector não suportado neste navegador.');
      return;
    }

    try {
      const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
      const video = document.createElement('video');
      video.srcObject = stream;
      await video.play();

      const detector = new (window as any).BarcodeDetector({ formats: ['qr_code'] });
      const timeout = Date.now() + 10000;

      while (Date.now() < timeout) {
        const codes = await detector.detect(video);
        if (codes.length > 0) {
          this.qrToken = codes[0].rawValue || '';
          break;
        }
        await new Promise((resolve) => setTimeout(resolve, 200));
      }

      stream.getTracks().forEach((track) => track.stop());
    } catch (error) {
      alert('Falha ao abrir câmera para leitura de QR.');
    }
  }
}

bootstrapApplication(AppComponent, {
  providers: [provideRouter(routes)]
});
