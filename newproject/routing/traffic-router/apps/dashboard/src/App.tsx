import { BrowserRouter, Link, Route, Routes } from 'react-router-dom';

import { RulesPage } from './pages/RulesPage';
import { SitesPage } from './pages/SitesPage';

export function App() {
  return <BrowserRouter>
    <header className="topbar"><Link to="/" className="brand">Traffic Router</Link><span>控制台</span></header>
    <main><Routes><Route path="/" element={<SitesPage />} /><Route path="/sites/:siteId/rules" element={<RulesPage />} /></Routes></main>
  </BrowserRouter>;
}
